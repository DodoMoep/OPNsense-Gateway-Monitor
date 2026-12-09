<?php

namespace App\Ingestion\Analysis;

use App\Ingestion\GatewayResolver;
use App\Models\Event;
use App\Models\FailoverEpisode;
use App\Models\FailoverEvent;
use App\Models\Firewall;
use App\Models\Gateway;
use App\Models\GatewayOutage;
use App\Models\RouteChange;
use App\Models\RoutingSnapshot;
use App\Services\EventRecorder;
use Carbon\CarbonImmutable;

/**
 * Classifies default route changes into failover / switch / failback / unclassified and
 * builds multi-step failover episodes (brief section 14).
 *
 * Rules (ADR-0005):
 * - A change away from the current route is a *failover* only with evidence that the
 *   previous gateway failed: it is listed in "ignoring down gateways" of the same routing run,
 *   or a log-confirmed outage of that gateway is open at the change. Otherwise the change is
 *   *unclassified* (could be manual).
 * - Inside an open episode every further change is a *switch*, returning to the episode's
 *   origin gateway is a *failback* and closes the episode.
 * - Confidence: system log + evidence = confirmed; routing-table derived = derived; origin
 *   guessed without a known previous route = assumed.
 * - A route change never proves that traffic actually used the new gateway.
 */
class FailoverAnalyzer
{
    public function __construct(
        private readonly GatewayResolver $resolver,
        private readonly EventRecorder $events,
    ) {}

    public function rebuild(Firewall $firewall, string $family, CarbonImmutable $from): void
    {
        $episode = $this->reset($firewall, $family, $from);
        $current = $this->routeBefore($firewall, $family, $from);

        $changes = RouteChange::query()->where('firewall_id', $firewall->id)->where('address_family', $family)
            ->where('changed_at', '>=', $from)->orderBy('changed_at')->orderBy('id')->get();

        foreach ($changes as $change) {
            $at = CarbonImmutable::parse($change->changed_at, 'UTC');
            $toGateway = $change->to_gateway_id ? Gateway::find($change->to_gateway_id) : $this->resolver->byIp($firewall, $change->to_ip);
            $fromIp = $current['ip'] ?? null;

            if ($fromIp !== null && $fromIp === $change->to_ip) {
                $change->update(['classification' => 'unchanged', 'from_ip' => $fromIp, 'from_gateway_id' => $current['gateway_id'] ?? null, 'failover_episode_id' => $episode?->id]);

                continue;
            }

            $fromGateway = $fromIp !== null ? $this->resolver->byIp($firewall, $fromIp) : null;
            $downNames = array_values(array_filter((array) ($change->down_gateways ?? []), 'is_string'));
            $classification = 'unclassified';
            $confidence = $change->source === 'system_log' ? $change->confidence : 'derived';
            $type = null;

            if ($episode !== null) {
                if ($change->to_ip === $episode->origin_ip) {
                    $classification = 'failback';
                    $type = 'failback';
                } else {
                    $classification = 'switch';
                    $type = 'switch';
                }
            } elseif ($fromIp === null) {
                if ($downNames !== []) {
                    $origin = $this->bestGatewayByName($firewall, $downNames);
                    if ($origin !== null && $origin->gateway_ip !== $change->to_ip) {
                        $classification = 'failover';
                        $type = 'failover';
                        $confidence = 'assumed';
                        $fromGateway = $origin;
                        $fromIp = $origin->gateway_ip;
                    }
                }
                if ($type === null) {
                    $classification = 'initial';
                }
            } elseif ($this->previousFailed($fromGateway, $downNames, $at)) {
                $classification = 'failover';
                $type = 'failover';
            }

            if ($type === 'failover') {
                $episode = FailoverEpisode::create([
                    'firewall_id' => $firewall->id,
                    'address_family' => $family,
                    'origin_gateway_id' => $fromGateway?->id,
                    'origin_ip' => $fromIp,
                    'started_at' => $at,
                    'status' => 'open',
                    'step_count' => 0,
                    'cause' => $this->cause($fromGateway, $downNames),
                    'confidence' => $confidence,
                ]);
            }

            if ($episode !== null && $type !== null) {
                // Close the previous step.
                $last = FailoverEvent::query()->where('failover_episode_id', $episode->id)->orderByDesc('sequence')->first();
                if ($last !== null && $last->ended_at === null) {
                    $last->update(['ended_at' => $at, 'duration_seconds' => (int) $last->started_at->diffInSeconds($at, true)]);
                }
                $sequence = ($last->sequence ?? 0) + 1;
                $event = FailoverEvent::create([
                    'failover_episode_id' => $episode->id,
                    'route_change_id' => $change->id,
                    'firewall_id' => $firewall->id,
                    'address_family' => $family,
                    'sequence' => $sequence,
                    'type' => $type,
                    'from_gateway_id' => $fromGateway?->id,
                    'from_ip' => $fromIp,
                    'to_gateway_id' => $toGateway?->id,
                    'to_ip' => $change->to_ip,
                    'started_at' => $at,
                    'ended_at' => $type === 'failback' ? $at : null,
                    'duration_seconds' => $type === 'failback' ? 0 : null,
                    'cause' => $this->cause($fromGateway, $downNames),
                    'related_outage_ids' => $this->relatedOutages($fromGateway, $at),
                    'confidence' => $confidence,
                ]);
                $episode->confidence = self::weaker($episode->confidence, $confidence);

                if ($type === 'failback') {
                    $episode->fill([
                        'ended_at' => $at,
                        'duration_seconds' => (int) $episode->started_at->diffInSeconds($at, true),
                        'status' => 'closed',
                    ]);
                }
                $this->refreshPath($episode);
                $this->emit($firewall, $episode, $event, $toGateway, $fromGateway);
                if ($type === 'failback') {
                    $change->update(['classification' => $classification, 'from_ip' => $fromIp, 'from_gateway_id' => $fromGateway?->id, 'to_gateway_id' => $toGateway?->id, 'failover_episode_id' => $episode->id]);
                    $episode = null;
                    $current = ['ip' => $change->to_ip, 'gateway_id' => $toGateway?->id];

                    continue;
                }
            } else {
                $this->events->record(
                    Event::DEFAULT_ROUTE_CHANGED, $at, 'warning', $confidence,
                    sprintf('%s default route (%s) changed %s -> %s (%s)', $firewall->name, $family, $fromIp ?? '?', $change->to_ip, $classification),
                    "fw:{$firewall->id}:{$family}:{$at->getTimestamp()}:{$change->to_ip}",
                    firewall: $firewall, gateway: $toGateway,
                    details: ['family' => $family, 'from_ip' => $fromIp, 'to_ip' => $change->to_ip, 'classification' => $classification, 'source' => $change->source, 'down_gateways' => $downNames],
                    subject: $change, rawLogId: $change->raw_log_id,
                );
            }

            $change->update([
                'classification' => $classification,
                'from_ip' => $fromIp,
                'from_gateway_id' => $fromGateway?->id,
                'to_gateway_id' => $toGateway?->id,
                'failover_episode_id' => $episode?->id,
            ]);
            $current = ['ip' => $change->to_ip, 'gateway_id' => $toGateway?->id];
        }
    }

    /**
     * Removes derived records after $from and reopens the episode spanning $from.
     */
    private function reset(Firewall $firewall, string $family, CarbonImmutable $from): ?FailoverEpisode
    {
        FailoverEpisode::query()->where('firewall_id', $firewall->id)->where('address_family', $family)
            ->where('started_at', '>=', $from)->delete();

        $episode = FailoverEpisode::query()->where('firewall_id', $firewall->id)->where('address_family', $family)
            ->where('started_at', '<', $from)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $from))
            ->orderByDesc('started_at')->first();

        if ($episode !== null) {
            FailoverEvent::query()->where('failover_episode_id', $episode->id)->where('started_at', '>=', $from)->delete();
            FailoverEvent::query()->where('failover_episode_id', $episode->id)->where('ended_at', '>=', $from)
                ->update(['ended_at' => null, 'duration_seconds' => null]);
            $episode->update(['ended_at' => null, 'duration_seconds' => null, 'status' => 'open']);
            $this->refreshPath($episode);
        }

        return $episode;
    }

    /**
     * @return array{ip: string, gateway_id: ?int}|null
     */
    private function routeBefore(Firewall $firewall, string $family, CarbonImmutable $from): ?array
    {
        $change = RouteChange::query()->where('firewall_id', $firewall->id)->where('address_family', $family)
            ->where('changed_at', '<', $from)->where('classification', '!=', 'unchanged')
            ->orderByDesc('changed_at')->orderByDesc('id')->first();
        if ($change !== null) {
            return ['ip' => $change->to_ip, 'gateway_id' => $change->to_gateway_id];
        }
        $snapshot = RoutingSnapshot::query()->where('firewall_id', $firewall->id)->where('address_family', $family)
            ->where('valid_from', '<', $from)->orderByDesc('valid_from')->first();
        $routes = $snapshot?->default_routes ?? [];
        if (count($routes) === 1) {
            return ['ip' => $routes[0]['gateway'], 'gateway_id' => $this->resolver->byIp($firewall, $routes[0]['gateway'])?->id];
        }

        return null; // unknown or ambiguous
    }

    /**
     * @param  list<string>  $downNames
     */
    private function previousFailed(?Gateway $previous, array $downNames, CarbonImmutable $at): bool
    {
        if ($previous === null) {
            return false;
        }
        if (in_array($previous->name, $downNames, true)) {
            return true;
        }
        $window = (int) config('ogm.state.failover_correlation_seconds');

        return GatewayOutage::query()->where('gateway_id', $previous->id)
            ->whereIn('kind', ['down', 'packet_loss', 'high_latency'])
            ->where(fn ($q) => $q->whereNull('started_at')->orWhere('started_at', '<=', $at->addSeconds($window)))
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $at->subSeconds(5)))
            ->exists();
    }

    /**
     * @param  list<string>  $names
     */
    private function bestGatewayByName(Firewall $firewall, array $names): ?Gateway
    {
        return Gateway::query()->where('firewall_id', $firewall->id)->whereIn('name', $names)
            ->orderByRaw('priority IS NULL')->orderBy('priority')->first();
    }

    /**
     * @param  list<string>  $downNames
     */
    private function cause(?Gateway $from, array $downNames): ?string
    {
        if ($downNames !== []) {
            return 'down: '.implode(', ', $downNames);
        }
        if ($from === null) {
            return null;
        }
        $outage = GatewayOutage::query()->where('gateway_id', $from->id)->orderByDesc('id')->first();

        return $outage ? "{$from->name}: {$outage->kind}" : null;
    }

    /**
     * @return list<int>
     */
    private function relatedOutages(?Gateway $gateway, CarbonImmutable $at): array
    {
        if ($gateway === null) {
            return [];
        }
        $window = (int) config('ogm.state.failover_correlation_seconds');

        return GatewayOutage::query()->where('gateway_id', $gateway->id)
            ->where(fn ($q) => $q->whereNull('started_at')->orWhere('started_at', '<=', $at->addSeconds($window)))
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $at->subSeconds($window)))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function refreshPath(FailoverEpisode $episode): void
    {
        $events = FailoverEvent::query()->where('failover_episode_id', $episode->id)->orderBy('sequence')->get();
        $path = [];
        foreach ($events as $event) {
            if ($event->type === 'failback') {
                continue;
            }
            $end = $event->ended_at ?? $episode->ended_at;
            $path[] = [
                'gateway_id' => $event->to_gateway_id,
                'ip' => $event->to_ip,
                'name' => $event->to_gateway_id ? Gateway::query()->whereKey($event->to_gateway_id)->value('name') : null,
                'from' => $event->started_at->toIso8601ZuluString(),
                'to' => $end?->toIso8601ZuluString(),
                'seconds' => $end ? (int) $event->started_at->diffInSeconds($end, true) : null,
            ];
        }
        $episode->path = $path;
        $episode->step_count = $events->count();
        $episode->save();
    }

    private function emit(Firewall $firewall, FailoverEpisode $episode, FailoverEvent $event, ?Gateway $to, ?Gateway $from): void
    {
        $type = $event->type === 'failback' ? Event::FAILBACK : ($event->type === 'failover' ? Event::FAILOVER : Event::DEFAULT_ROUTE_CHANGED);
        $at = CarbonImmutable::parse($event->started_at);
        $this->events->record(
            $type, $at, $event->type === 'failback' ? 'info' : 'warning', $event->confidence,
            sprintf('%s: %s %s -> %s', $firewall->name, $event->type, $from?->name ?? $event->from_ip ?? '?', $to?->name ?? $event->to_ip),
            "fw:{$firewall->id}:{$episode->address_family}:{$at->getTimestamp()}:{$event->to_ip}",
            firewall: $firewall, gateway: $to,
            details: [
                'episode_id' => $episode->id, 'sequence' => $event->sequence, 'family' => $episode->address_family,
                'from_ip' => $event->from_ip, 'to_ip' => $event->to_ip,
                'episode_duration_seconds' => $episode->duration_seconds, 'cause' => $event->cause,
            ],
            subject: $episode,
        );
    }

    public static function weaker(string $a, string $b): string
    {
        $rank = ['confirmed' => 3, 'derived' => 2, 'assumed' => 1, 'unknown' => 0];

        return ($rank[$a] ?? 0) <= ($rank[$b] ?? 0) ? $a : $b;
    }
}
