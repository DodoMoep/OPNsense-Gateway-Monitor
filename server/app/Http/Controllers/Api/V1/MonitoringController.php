<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Ingestion\Analysis\GroupEvaluator;
use App\Models\Collector;
use App\Models\Customer;
use App\Models\Event;
use App\Models\FailoverEpisode;
use App\Models\FailoverEvent;
use App\Models\Firewall;
use App\Models\FirewallCapability;
use App\Models\Gateway;
use App\Models\GatewayGroup;
use App\Models\GatewayGroupMember;
use App\Models\GatewayMeasurement;
use App\Models\GatewayOutage;
use App\Models\Site;
use App\Models\User;
use App\Services\Statistics\StatisticsService;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only monitoring API. Every query is tenant scoped; foreign objects answer 404.
 * Responses never contain credentials.
 */
class MonitoringController extends Controller
{
    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function visible(Request $request, Model $model): void
    {
        abort_unless(method_exists($model, 'isVisibleTo') && $model->isVisibleTo($this->user($request)), 404);
    }

    /**
     * @param  callable(mixed): array<string,mixed>  $map
     */
    private function paginate(Request $request, Builder $query, callable $map): JsonResponse
    {
        $perPage = max(1, min(200, $request->integer('per_page', 50)));
        /** @var LengthAwarePaginator $page */
        $page = $query->paginate($perPage)->withQueryString();

        return new JsonResponse([
            'data' => array_map($map, $page->items()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
            'links' => ['next' => $page->nextPageUrl(), 'prev' => $page->previousPageUrl()],
        ]);
    }

    private static function ts(?DateTimeInterface $value): ?string
    {
        return $value ? CarbonImmutable::parse($value)->toIso8601ZuluString() : null;
    }

    /**
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function range(Request $request): array
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);

        return [
            $request->filled('from') ? CarbonImmutable::parse((string) $request->input('from'))->utc() : null,
            $request->filled('to') ? CarbonImmutable::parse((string) $request->input('to'))->utc() : null,
        ];
    }

    public function customers(Request $request): JsonResponse
    {
        return $this->paginate($request, Customer::query()->visibleTo($this->user($request))->orderBy('name'), fn (Customer $c) => [
            'id' => $c->id, 'name' => $c->name, 'customer_number' => $c->customer_number, 'status' => $c->status, 'timezone' => $c->timezone,
        ]);
    }

    public function sites(Request $request): JsonResponse
    {
        $query = Site::query()->visibleTo($this->user($request))
            ->when($request->integer('customer_id'), fn ($q, $id) => $q->where('customer_id', $id))->orderBy('name');

        return $this->paginate($request, $query, fn (Site $s) => [
            'id' => $s->id, 'customer_id' => $s->customer_id, 'name' => $s->name, 'code' => $s->code, 'status' => $s->status, 'timezone' => $s->timezone,
        ]);
    }

    public function firewalls(Request $request): JsonResponse
    {
        $query = Firewall::query()->visibleTo($this->user($request))
            ->when($request->integer('customer_id'), fn ($q, $id) => $q->where('customer_id', $id))
            ->when($request->integer('site_id'), fn ($q, $id) => $q->where('site_id', $id))->orderBy('name');

        return $this->paginate($request, $query, fn (Firewall $f) => self::firewallData($f));
    }

    /**
     * @return array<string,mixed>
     */
    private static function firewallData(Firewall $f): array
    {
        return [
            'id' => $f->id, 'customer_id' => $f->customer_id, 'site_id' => $f->site_id, 'name' => $f->name,
            'hostname' => $f->hostname, 'monitoring_mode' => $f->monitoring_mode, 'collector_id' => $f->collector_id,
            'enabled' => $f->is_enabled, 'maintenance_mode' => $f->maintenance_mode, 'reachability' => $f->reachability,
            'last_success_at' => self::ts($f->last_success_at), 'last_data_at' => self::ts($f->last_data_at),
            'last_sync_at' => self::ts($f->last_sync_at), 'opnsense_version' => $f->opnsense_version,
        ];
    }

    public function firewallStatus(Request $request, Firewall $firewall): JsonResponse
    {
        $this->visible($request, $firewall);
        $gateways = $firewall->gateways()->where('present_in_config', true)->get();

        return new JsonResponse(['data' => self::firewallData($firewall) + [
            'last_error_class' => $firewall->last_error_class,
            'gateways_total' => $gateways->count(),
            'gateways_by_state' => $gateways->countBy('state'),
            'open_outages' => GatewayOutage::query()->where('firewall_id', $firewall->id)->where('status', 'open')->count(),
            'open_failover_episodes' => FailoverEpisode::query()->where('firewall_id', $firewall->id)->where('status', 'open')->count(),
            'open_warnings' => $firewall->warnings()->whereNull('resolved_at')->count(),
            'capabilities' => $firewall->capabilities()->get()->mapWithKeys(fn (FirewallCapability $c) => [$c->capability => $c->status]),
        ]]);
    }

    /**
     * @return array<string,mixed>
     */
    private static function gatewayData(Gateway $g): array
    {
        return [
            'id' => $g->id, 'firewall_id' => $g->firewall_id, 'uuid' => $g->uuid, 'name' => $g->name, 'label' => $g->label(),
            'interface' => $g->interface, 'interface_description' => $g->interface_description, 'address_family' => $g->address_family,
            'gateway_ip' => $g->gateway_ip, 'monitor_ip' => $g->monitor_ip, 'priority' => $g->priority, 'connection_type' => $g->connection_type,
            'state' => $g->state, 'raw_status' => $g->raw_status, 'rtt_ms' => $g->rtt_ms, 'rttd_ms' => $g->rttd_ms, 'loss_pct' => $g->loss_pct,
            'is_default_route' => $g->is_default_route, 'monitoring_disabled' => $g->monitoring_disabled, 'disabled' => $g->is_disabled,
            'present_in_config' => $g->present_in_config, 'last_measured_at' => self::ts($g->last_measured_at),
            'last_state_change_at' => self::ts($g->last_state_change_at),
        ];
    }

    public function firewallGateways(Request $request, Firewall $firewall): JsonResponse
    {
        $this->visible($request, $firewall);

        return new JsonResponse(['data' => $firewall->gateways()->orderBy('priority')->get()->map(fn (Gateway $g) => self::gatewayData($g))]);
    }

    public function defaultGateways(Request $request, Firewall $firewall): JsonResponse
    {
        $this->visible($request, $firewall);

        return new JsonResponse(['data' => $firewall->gateways()->where('is_default_route', true)->get()->map(fn (Gateway $g) => self::gatewayData($g) + [
            'default_route_since' => self::ts($g->default_route_since),
        ]), 'note' => 'A default route does not prove that traffic flows through the gateway.']);
    }

    public function gatewayGroups(Request $request, Firewall $firewall): JsonResponse
    {
        $this->visible($request, $firewall);
        $groups = $firewall->gatewayGroups()->with('members.gateway')->get();

        return new JsonResponse(['data' => $groups->map(function (GatewayGroup $group) {
            $derived = GroupEvaluator::derive($group);

            return [
                'id' => $group->id, 'uuid' => $group->uuid, 'name' => $group->name, 'description' => $group->description,
                'trigger' => $group->trigger, 'pool_options' => $group->pool_options, 'present_in_config' => $group->present_in_config,
                'derived' => ['status' => $derived['status'], 'active_tier' => $derived['tier'], 'confidence' => 'derived'],
                'members' => $group->members->map(fn (GatewayGroupMember $m) => [
                    'gateway_name' => $m->gateway_name, 'gateway_id' => $m->gateway_id, 'tier' => $m->tier,
                    'missing' => $m->is_missing, 'state' => $m->gateway?->state, 'reported_status' => $m->reported_status,
                ]),
            ];
        })]);
    }

    public function gatewayStatus(Request $request, Gateway $gateway): JsonResponse
    {
        $this->visible($request, $gateway);

        return new JsonResponse(['data' => self::gatewayData($gateway) + ['thresholds' => $gateway->thresholds]]);
    }

    public function measurements(Request $request, Gateway $gateway): JsonResponse
    {
        $this->visible($request, $gateway);
        [$from, $to] = $this->range($request);
        $query = GatewayMeasurement::query()->where('gateway_id', $gateway->id)
            ->where('measured_at', '>=', $from ?? now()->subDay())->when($to, fn ($q) => $q->where('measured_at', '<=', $to))
            ->orderBy('measured_at');

        return $this->paginate($request, $query, fn (GatewayMeasurement $m) => [
            'measured_at' => self::ts($m->measured_at), 'rtt_ms' => $m->rtt_ms, 'rttd_ms' => $m->rttd_ms,
            'loss_pct' => $m->loss_pct, 'state' => $m->state, 'raw_status' => $m->raw_status, 'source' => $m->source,
        ]);
    }

    public function outages(Request $request, Gateway $gateway): JsonResponse
    {
        $this->visible($request, $gateway);
        [$from, $to] = $this->range($request);
        $query = GatewayOutage::query()->where('gateway_id', $gateway->id)
            ->when($from, fn ($q) => $q->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $from)))
            ->when($to, fn ($q) => $q->where(fn ($q) => $q->whereNull('started_at')->orWhere('started_at', '<=', $to)))
            ->orderByDesc('id');

        return $this->paginate($request, $query, fn (GatewayOutage $o) => [
            'id' => $o->id, 'kind' => $o->kind, 'started_at' => self::ts($o->started_at), 'start_lower_bound' => self::ts($o->start_lower_bound),
            'ended_at' => self::ts($o->ended_at), 'duration_seconds' => $o->duration_seconds, 'status' => $o->status,
            'cause' => $o->cause, 'source' => $o->source, 'confidence' => $o->confidence,
        ]);
    }

    public function statistics(Request $request, Gateway $gateway, StatisticsService $statistics): JsonResponse
    {
        $this->visible($request, $gateway);
        [$from, $to] = $this->range($request);
        $to ??= CarbonImmutable::now('UTC');
        $from ??= $to->subDay();
        abort_if($from->greaterThanOrEqualTo($to), 422, 'from must be before to');

        return new JsonResponse(['data' => ['from' => self::ts($from), 'to' => self::ts($to)] + $statistics->forGateway($gateway, $from, $to)]);
    }

    public function failoverEvents(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $query = FailoverEpisode::query()->visibleTo($this->user($request))->with(['events', 'originGateway', 'firewall'])
            ->when($request->integer('firewall_id'), fn ($q, $id) => $q->where('firewall_id', $id))
            ->when($request->input('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($from, fn ($q) => $q->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $from)))
            ->when($to, fn ($q) => $q->where('started_at', '<=', $to))
            ->orderByDesc('started_at');

        return $this->paginate($request, $query, fn (FailoverEpisode $e) => [
            'id' => $e->id, 'firewall_id' => $e->firewall_id, 'customer_id' => $e->firewall->customer_id, 'site_id' => $e->firewall->site_id,
            'address_family' => $e->address_family, 'origin_gateway' => $e->originGateway?->name, 'origin_ip' => $e->origin_ip,
            'started_at' => self::ts($e->started_at), 'ended_at' => self::ts($e->ended_at), 'duration_seconds' => $e->duration_seconds,
            'status' => $e->status, 'cause' => $e->cause, 'confidence' => $e->confidence, 'path' => $e->path,
            'steps' => $e->events->sortBy('sequence')->values()->map(fn (FailoverEvent $s) => [
                'sequence' => $s->sequence, 'type' => $s->type, 'from_ip' => $s->from_ip, 'to_ip' => $s->to_ip,
                'started_at' => self::ts($s->started_at), 'ended_at' => self::ts($s->ended_at), 'duration_seconds' => $s->duration_seconds,
                'confidence' => $s->confidence,
            ]),
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $query = Event::query()->visibleTo($this->user($request))
            ->when($request->input('type'), fn ($q, $t) => $q->whereIn('type', explode(',', (string) $t)))
            ->when($request->input('severity'), fn ($q, $s) => $q->where('severity', $s))
            ->when($request->integer('customer_id'), fn ($q, $id) => $q->where('customer_id', $id))
            ->when($request->integer('site_id'), fn ($q, $id) => $q->where('site_id', $id))
            ->when($request->integer('firewall_id'), fn ($q, $id) => $q->where('firewall_id', $id))
            ->when($request->integer('gateway_id'), fn ($q, $id) => $q->where('gateway_id', $id))
            ->when($from, fn ($q) => $q->where('occurred_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('occurred_at', '<=', $to))
            ->orderByDesc('occurred_at')->orderByDesc('id');

        return $this->paginate($request, $query, fn (Event $e) => [
            'id' => $e->uuid, 'type' => $e->type, 'severity' => $e->severity, 'confidence' => $e->confidence,
            'occurred_at' => self::ts($e->occurred_at), 'received_at' => self::ts($e->received_at), 'historical' => $e->is_historical,
            'customer_id' => $e->customer_id, 'site_id' => $e->site_id, 'firewall_id' => $e->firewall_id, 'gateway_id' => $e->gateway_id,
            'collector_id' => $e->collector_id, 'summary' => $e->summary, 'details' => $e->details,
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    private static function collectorData(Collector $c): array
    {
        return [
            'id' => $c->id, 'uuid' => $c->uuid, 'name' => $c->name, 'customer_id' => $c->customer_id, 'site_id' => $c->site_id,
            'status' => $c->status, 'connectivity' => $c->connectivity, 'version' => $c->version, 'architecture' => $c->architecture,
            'protocol_version' => $c->protocol_version, 'last_heartbeat_at' => self::ts($c->last_heartbeat_at),
            'last_sync_at' => self::ts($c->last_sync_at), 'pending_records' => $c->pending_records, 'buffer_bytes' => $c->buffer_bytes,
            'oldest_pending_at' => self::ts($c->oldest_pending_at), 'free_disk_bytes' => $c->free_disk_bytes, 'health' => $c->health,
            'config_version' => $c->config_version, 'applied_config_version' => $c->applied_config_version, 'clock_skew_ms' => $c->clock_skew_ms,
        ];
    }

    public function collectors(Request $request): JsonResponse
    {
        return $this->paginate($request, Collector::query()->visibleTo($this->user($request))->orderBy('name'), fn (Collector $c) => self::collectorData($c));
    }

    public function collectorStatus(Request $request, Collector $collector): JsonResponse
    {
        $this->visible($request, $collector);

        return new JsonResponse(['data' => self::collectorData($collector) + ['firewall_count' => $collector->firewalls()->count()]]);
    }
}
