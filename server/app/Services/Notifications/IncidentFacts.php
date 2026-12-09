<?php

namespace App\Services\Notifications;

use App\Models\Event;
use App\Models\FailoverEpisode;
use App\Models\Gateway;
use App\Models\GatewayOutage;
use App\Models\NotificationIncident;
use App\Models\RouteChange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Facts about an incident for messages: affected gateways and their outage intervals,
 * failover episode, replacement default routes and the current default route.
 * Only stored facts are used; anything that cannot be determined is reported as unknown.
 */
class IncidentFacts
{
    /**
     * @param  Collection<int, Event>  $events
     * @return array<string, mixed>
     */
    public function build(NotificationIncident $incident, Collection $events, Format $f, string $kind): array
    {
        $from = CarbonImmutable::parse($incident->opened_at);
        $to = $incident->resolved_at ? CarbonImmutable::parse($incident->resolved_at) : CarbonImmutable::now('UTC');
        $window = (int) config('ogm.notifications.correlation_window_seconds', 30);

        $episode = $incident->failoverEpisode
            ?? ($incident->firewall_id ? FailoverEpisode::query()->where('firewall_id', $incident->firewall_id)
                ->where('started_at', '>=', $from->subSeconds($window))->where('started_at', '<=', $to)
                ->orderBy('started_at')->first() : null);

        $gatewayIds = $events->pluck('gateway_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($episode?->origin_gateway_id) {
            $gatewayIds[] = (int) $episode->origin_gateway_id;
        }
        $gateways = Gateway::query()->whereIn('id', array_values(array_unique($gatewayIds)))->orderBy('name')->get();
        $downTypes = [Event::GATEWAY_DOWN, Event::GATEWAY_PACKET_LOSS, Event::GATEWAY_HIGH_LATENCY, Event::GATEWAY_DEGRADED];

        $gatewayRows = [];
        $affected = [];
        foreach ($gateways as $gateway) {
            $outages = GatewayOutage::query()->where('gateway_id', $gateway->id)
                ->where('started_at', '<=', $to)
                ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $from->subSeconds($window)))
                ->orderBy('started_at')->get();
            $hadProblem = $events->contains(fn (Event $e) => (int) $e->gateway_id === $gateway->id && in_array($e->type, $downTypes, true));
            if ($hadProblem || $outages->isNotEmpty()) {
                $affected[] = self::label($gateway);
            }
            $start = $outages->first()?->started_at;
            $ongoing = $outages->contains(fn ($o) => $o->ended_at === null);
            $end = $ongoing ? null : $outages->max('ended_at');
            $seconds = $outages->isEmpty() ? null : (int) $outages->sum(fn ($o) => $o->ended_at
                ? $o->started_at->diffInSeconds($o->ended_at, true)
                : $o->started_at->diffInSeconds(CarbonImmutable::now('UTC'), true));
            $gatewayRows[] = [
                'name' => $gateway->name,
                'label' => self::label($gateway),
                'status' => $gateway->state,
                'status_label' => __('state.'.$gateway->state, [], $f->locale),
                'latency' => $gateway->rtt_ms !== null ? $f->number((float) $gateway->rtt_ms, 1, ' ms') : $f->unknown(),
                'packet_loss' => $gateway->loss_pct !== null ? $f->number((float) $gateway->loss_pct, 1, ' %') : $f->unknown(),
                'outage_started_at' => $start ? $f->dateTime($start) : '',
                'outage_ended_at' => $outages->isEmpty() ? '' : ($ongoing ? ($f->locale === 'de' ? 'andauernd' : 'ongoing') : $f->dateTime($end ? CarbonImmutable::parse($end) : null)),
                'outage_duration' => $outages->isEmpty() ? '' : $f->duration($seconds),
                'is_default_route' => (bool) $gateway->is_default_route,
            ];
        }

        // Default route changes during the incident.
        $changes = $incident->firewall_id ? RouteChange::query()->where('firewall_id', $incident->firewall_id)
            ->where('changed_at', '>=', $from->subSeconds($window))->where('changed_at', '<=', $to)
            ->orderBy('changed_at')->get() : collect();
        $origin = $episode?->origin_gateway_id ? (int) $episode->origin_gateway_id : ($changes->first()?->from_gateway_id ? (int) $changes->first()->from_gateway_id : null);
        $replacement = [];
        $replacementSeconds = 0;
        $lastReplacement = null;
        foreach ($changes as $i => $change) {
            if ($change->to_gateway_id === null || (int) $change->to_gateway_id === $origin) {
                continue;
            }
            $next = $changes->get($i + 1);
            $until = $next?->changed_at ?? ($incident->resolved_at ? null : CarbonImmutable::now('UTC'));
            $seconds = $until ? (int) $change->changed_at->diffInSeconds($until, true) : null;
            $gw = Gateway::query()->find($change->to_gateway_id);
            $replacement[] = [
                'gateway' => $gw ? self::label($gw) : ($change->to_ip ?? $f->unknown()),
                'from' => $f->dateTime($change->changed_at),
                'to' => $until ? $f->dateTime(CarbonImmutable::parse($until)) : $f->unknown(),
                'duration' => $f->duration($seconds),
            ];
            $replacementSeconds += $seconds ?? 0;
            $lastReplacement = $gw ? self::label($gw) : $change->to_ip;
        }

        $currentDefault = $incident->firewall_id ? Gateway::query()->where('firewall_id', $incident->firewall_id)
            ->where('is_default_route', true)->orderByRaw("CASE WHEN address_family = 'inet' THEN 0 ELSE 1 END")->first() : null;
        $originGateway = $origin ? Gateway::query()->find($origin) : null;
        $failovers = $events->where('type', Event::FAILOVER);
        $detected = $episode !== null || $failovers->isNotEmpty();

        return [
            'gateways' => $gatewayRows,
            'affected_gateways' => implode(', ', $affected),
            'affected_count' => count($affected),
            'replacement_routes' => $replacement,
            'default_route' => [
                'current' => $currentDefault ? self::label($currentDefault) : '',
                'confirmed' => $currentDefault !== null,
            ],
            'failover' => [
                'detected' => $detected,
                'previous_gateway' => $originGateway ? self::label($originGateway) : ($detected ? $f->unknown() : ''),
                'current_gateway' => $lastReplacement ?? ($currentDefault ? self::label($currentDefault) : ($detected ? $f->unknown() : '')),
                'multi_stage' => $failovers->count() > 1 || (int) ($episode->step_count ?? 0) > 1,
                'failback_detected' => $events->contains(fn (Event $e) => $e->type === Event::FAILBACK)
                    || ($episode !== null && $episode->status !== 'open' && $currentDefault !== null && $originGateway !== null && $currentDefault->id === $originGateway->id),
                'replacement_gateway' => $lastReplacement ?? '',
                'replacement_duration' => $replacement !== [] ? $f->duration($replacementSeconds) : '',
            ],
        ];
    }

    public static function label(Gateway $gateway): string
    {
        return trim($gateway->name.($gateway->display_label && $gateway->display_label !== $gateway->name ? ' '.$gateway->display_label : ''));
    }
}
