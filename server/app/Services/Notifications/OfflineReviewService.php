<?php

namespace App\Services\Notifications;

use App\Models\Collector;
use App\Models\CollectorAvailability;
use App\Models\DataGap;
use App\Models\Event;
use App\Models\FailoverEvent;
use App\Models\Firewall;
use App\Models\FirewallAvailability;
use App\Models\GatewayMeasurement;
use App\Models\GatewayOutage;
use App\Models\NotificationIncident;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Retrospective summary after an offline phase (ADR-0009): late (historical) events are not
 * sent one by one. Once no further late events arrived for the quiet period and the collector
 * backlog is empty, one review per firewall (or collector) is created. If the backlog is still
 * not empty after the maximum wait, the review is sent and marked as incomplete.
 */
class OfflineReviewService
{
    public function __construct(private readonly IncidentNotifier $notifier) {}

    public function run(): int
    {
        $quiet = NotificationSettings::int('offline_review_quiet_seconds', 300);
        $maxWait = NotificationSettings::int('offline_review_max_wait_seconds', 1800);
        $now = CarbonImmutable::now('UTC');

        $reviewed = DB::table('notification_incident_events')
            ->join('notification_incidents', 'notification_incidents.id', '=', 'notification_incident_events.notification_incident_id')
            ->where('notification_incidents.kind', NotificationIncident::KIND_OFFLINE_REVIEW)
            ->select('notification_incident_events.event_id');
        $pending = Event::query()->where('is_historical', true)
            ->where('received_at', '>=', $now->subDays(7))
            ->whereNotIn('type', Event::SYSTEM_TYPES)
            ->whereNotIn('id', $reviewed)
            ->orderBy('occurred_at')->get();

        $created = 0;
        foreach ($pending->groupBy(fn (Event $e) => $e->firewall_id ? 'fw:'.$e->firewall_id : 'col:'.$e->collector_id) as $scope => $events) {
            $lastReceived = CarbonImmutable::parse($events->max('received_at'));
            if ($lastReceived->gt($now->subSeconds($quiet))) {
                continue; // still receiving late data
            }
            /** @var Event $first */
            $first = $events->first();
            $firewall = $first->firewall_id ? Firewall::query()->find($first->firewall_id) : null;
            $collector = $first->collector_id ? Collector::query()->find($first->collector_id)
                : ($firewall?->collector_id ? Collector::query()->find($firewall->collector_id) : null);
            $pendingRecords = (int) ($collector->pending_records ?? 0);
            $incomplete = false;
            if ($pendingRecords > 0) {
                if ($lastReceived->gt($now->subSeconds($maxWait))) {
                    continue; // backlog still being synchronized
                }
                $incomplete = true;
            }
            $created += $this->review((string) $scope, $events, $firewall, $collector, $incomplete, $pendingRecords);
        }

        return $created;
    }

    /**
     * @param  Collection<int, Event>  $events
     */
    private function review(string $scope, Collection $events, ?Firewall $firewall, ?Collector $collector, bool $incomplete, int $pendingRecords): int
    {
        $from = CarbonImmutable::parse($events->min('occurred_at'));
        $to = CarbonImmutable::parse($events->max('occurred_at'));
        [$offlineFrom, $offlineTo] = $this->offlinePeriod($firewall, $collector, $from, $to);
        $periodFrom = $offlineFrom->min($from);
        $periodTo = $offlineTo->max($to);
        $gatewayIds = $firewall ? $firewall->gateways()->pluck('id')->all() : [];

        $gaps = DataGap::query()
            ->when($firewall, fn ($q) => $q->where('firewall_id', $firewall->id), fn ($q) => $q->where('collector_id', $collector?->id))
            ->where('reconstructable', false)
            ->where('started_at', '<=', $periodTo)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $periodFrom))
            ->orderBy('started_at')->limit(50)->get()
            ->map(fn (DataGap $gap) => [
                'from' => $gap->started_at?->toIso8601ZuluString(),
                'to' => $gap->ended_at?->toIso8601ZuluString(),
                'seconds' => $gap->started_at && $gap->ended_at ? (int) $gap->started_at->diffInSeconds($gap->ended_at, true) : null,
                'reason' => (string) $gap->reason,
            ])->all();

        $details = [
            'offline_from' => $offlineFrom->toIso8601ZuluString(),
            'offline_to' => $offlineTo->toIso8601ZuluString(),
            'offline_seconds' => (int) $offlineFrom->diffInSeconds($offlineTo, true),
            'events_count' => $events->count(),
            'measurements_count' => $gatewayIds === [] ? 0 : GatewayMeasurement::query()->whereIn('gateway_id', $gatewayIds)
                ->whereBetween('measured_at', [$periodFrom, $periodTo])->count(),
            'outages_count' => $gatewayIds === [] ? 0 : GatewayOutage::query()->whereIn('gateway_id', $gatewayIds)
                ->whereBetween('started_at', [$periodFrom, $periodTo])->count(),
            'failovers_count' => $firewall ? FailoverEvent::query()->where('firewall_id', $firewall->id)->where('type', 'failover')
                ->whereBetween('started_at', [$periodFrom, $periodTo])->count() : 0,
            'gaps' => $gaps,
            'incomplete' => $incomplete,
            'pending_records' => $pendingRecords,
        ];

        $incident = DB::transaction(function () use ($scope, $events, $firewall, $collector, $offlineFrom, $offlineTo, $details) {
            $incident = NotificationIncident::create([
                'uuid' => (string) Str::uuid7(),
                'kind' => NotificationIncident::KIND_OFFLINE_REVIEW,
                'customer_id' => $firewall->customer_id ?? $collector?->customer_id,
                'site_id' => $firewall->site_id ?? $collector?->site_id,
                'firewall_id' => $firewall?->id,
                'collector_id' => $collector?->id,
                'correlation_key' => 'review:'.$scope,
                'status' => 'resolved',
                'severity' => $events->contains(fn (Event $e) => $e->severity === 'critical') ? 'critical' : 'warning',
                'title' => 'Offline review',
                'opened_at' => $offlineFrom,
                'last_event_at' => $events->max('occurred_at'),
                'resolved_at' => $offlineTo,
                'is_historical' => true,
                'details' => $details,
            ]);
            $incident->events()->attach($events->pluck('id')->all());
            // Historical incidents of this scope are covered by the review.
            NotificationIncident::query()->where('correlation_key', 'h:'.$scope)->where('status', 'open')
                ->update(['status' => 'resolved', 'resolved_at' => $offlineTo]);

            return $incident;
        });

        $this->notifier->plan($incident);

        return 1;
    }

    /**
     * Offline phase from the availability history (collector offline / firewall unreachable)
     * around the late events; falls back to the time range of the events.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function offlinePeriod(?Firewall $firewall, ?Collector $collector, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $row = null;
        if ($collector !== null) {
            $row = CollectorAvailability::query()->where('collector_id', $collector->id)->where('state', 'offline')
                ->where('started_at', '<=', $to)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $from))
                ->orderBy('started_at')->first();
        }
        if ($row === null && $firewall !== null) {
            $row = FirewallAvailability::query()->where('firewall_id', $firewall->id)->where('state', 'unreachable')
                ->where('started_at', '<=', $to)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $from))
                ->orderBy('started_at')->first();
        }
        if ($row === null) {
            return [$from, $to];
        }
        $start = CarbonImmutable::parse($row->started_at);
        $end = $row->ended_at ? CarbonImmutable::parse($row->ended_at) : ($row->last_observed_at ? CarbonImmutable::parse($row->last_observed_at) : $to);

        return [$start, $end];
    }
}
