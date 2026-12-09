@extends('layouts.app')
@section('title', __('Dashboard'))
@section('refresh', '60')
@section('content')
<form method="GET" class="row g-2 mb-3">
    <div class="col-sm-4 col-lg-3">
        <select name="customer" class="form-select form-select-sm" data-autosubmit>
            <option value="">{{ __('All customers') }}</option>
            @foreach($customers as $customer)<option value="{{ $customer->id }}" @selected($filters['customer'] === $customer->id)>{{ $customer->name }}</option>@endforeach
        </select>
    </div>
    <div class="col-sm-4 col-lg-3">
        <select name="site" class="form-select form-select-sm" data-autosubmit>
            <option value="">{{ __('All sites') }}</option>
            @foreach($sites as $site)
                @if(! $filters['customer'] || $filters['customer'] === $site->customer_id)
                    <option value="{{ $site->id }}" @selected($filters['site'] === $site->id)>{{ $site->customer->name }} / {{ $site->name }}</option>
                @endif
            @endforeach
        </select>
    </div>
</form>

<div class="row row-cols-2 row-cols-md-4 row-cols-xl-8 g-3 mb-3">
    <x-kpi :label="__('Customers')" :value="$counts['customers']" icon="building" :href="route('customers.index')" />
    <x-kpi :label="__('Sites')" :value="$counts['sites']" icon="location-dot" :href="route('sites.index')" />
    <x-kpi :label="__('Firewalls')" :value="$counts['firewalls']" icon="shield-halved" :href="route('firewalls.index')" />
    <x-kpi :label="__('Gateways')" :value="$counts['gateways']" icon="network-wired" :href="route('gateways.index')" />
    <x-kpi :label="__('Active outages')" :value="$activeOutages->count()" icon="plug-circle-xmark" :variant="$activeOutages->isEmpty() ? 'success' : 'danger'" :href="route('outages.index', ['status' => 'open'])" />
    <x-kpi :label="__('Active failovers')" :value="$activeFailovers->count()" icon="shuffle" :variant="$activeFailovers->isEmpty() ? 'success' : 'warning'" :href="route('failover.index', ['status' => 'open'])" />
    <x-kpi :label="__('Configuration warnings')" :value="$warnings" icon="triangle-exclamation" :variant="$warnings ? 'warning' : 'success'" :href="route('warnings.index')" />
    <x-kpi :label="__('Data gaps (24 h)')" :value="$gaps" icon="chart-gantt" :variant="$gaps ? 'warning' : 'success'" />
</div>

<div class="row g-3">
    <div class="col-xl-4">
        <x-card :title="__('Firewall reachability')" icon="shield-halved">
            <div class="chart-container" style="height:200px"><canvas data-json="chart-reachability"></canvas></div>
            @php
                $reachColors = ['reachable' => '#198754', 'unreachable' => '#dc3545', 'api_error' => '#ffc107'];
                $chartReachability = ['type' => 'doughnut', 'data' => [
                    'labels' => $reachability->keys()->map(fn ($k) => __('state.'.$k))->values(),
                    'datasets' => [['data' => $reachability->values(), 'backgroundColor' => $reachability->keys()->map(fn ($k) => $reachColors[$k] ?? '#6c757d')->values()]],
                ]];
            @endphp
            <script type="application/json" id="chart-reachability">@json($chartReachability)</script>
            @if($problemFirewalls->isNotEmpty())
                <ul class="list-unstyled small mt-2 mb-0">
                    @foreach($problemFirewalls as $fw)
                        <li><x-state :value="$fw->reachability" /> <a href="{{ route('firewalls.show', $fw) }}">{{ $fw->site->name }} / {{ $fw->name }}</a></li>
                    @endforeach
                </ul>
            @endif
        </x-card>
    </div>
    <div class="col-xl-4">
        <x-card :title="__('Gateway states')" icon="network-wired">
            <div class="chart-container" style="height:200px"><canvas data-json="chart-gateways"></canvas></div>
            @php
                $stateColors = ['online' => '#198754', 'down' => '#dc3545', 'packet_loss' => '#fd7e14', 'high_latency' => '#ffc107', 'degraded' => '#ffc107', 'stale' => '#adb5bd', 'unknown' => '#6c757d', 'disabled' => '#343a40', 'monitoring_disabled' => '#0dcaf0'];
                $chartGateways = ['type' => 'doughnut', 'data' => [
                    'labels' => $gatewayStates->keys()->map(fn ($k) => __('state.'.$k))->values(),
                    'datasets' => [['data' => $gatewayStates->values(), 'backgroundColor' => $gatewayStates->keys()->map(fn ($k) => $stateColors[$k] ?? '#6c757d')->values()]],
                ]];
            @endphp
            <script type="application/json" id="chart-gateways">@json($chartGateways)</script>
        </x-card>
    </div>
    <div class="col-xl-4">
        <x-card :title="__('Collectors')" icon="satellite-dish" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Status') }}</th><th class="text-end">{{ __('Pending') }}</th><th>{{ __('Heartbeat') }}</th></tr></thead>
                <tbody>
                @forelse($collectors as $collector)
                    <tr>
                        <td><a href="{{ route('collectors.show', $collector) }}">{{ $collector->name }}</a></td>
                        <td><x-state :value="$collector->status === 'active' ? $collector->connectivity : $collector->status" /></td>
                        <td class="text-end">{{ number_format($collector->pending_records) }}</td>
                        <td><x-dt :value="$collector->last_heartbeat_at" /></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-body-secondary">{{ __('No collectors') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-card>
    </div>
</div>

<div class="row g-3">
    <div class="col-xl-6">
        <x-card :title="__('Active outages')" icon="plug-circle-xmark" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Gateway') }}</th><th>{{ __('Site') }}</th><th>{{ __('Kind') }}</th><th>{{ __('Since') }}</th><th>{{ __('Confidence') }}</th></tr></thead>
                <tbody>
                @forelse($activeOutages as $outage)
                    <tr>
                        <td><a href="{{ route('gateways.show', $outage->gateway) }}">{{ $outage->gateway->label() }}</a></td>
                        <td>{{ $outage->firewall->site->name }} / {{ $outage->firewall->name }}</td>
                        <td><x-state :value="$outage->kind" /></td>
                        <td><x-dt :value="$outage->started_at" /></td>
                        <td><x-confidence :value="$outage->confidence" /></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-success"><i class="fa-solid fa-check"></i> {{ __('No active outages') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-card>
        <x-card :title="__('Active failover episodes')" icon="shuffle" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Firewall') }}</th><th>{{ __('Original gateway') }}</th><th>{{ __('Path') }}</th><th>{{ __('Since') }}</th></tr></thead>
                <tbody>
                @forelse($activeFailovers as $episode)
                    <tr>
                        <td><a href="{{ route('failover.show', $episode) }}">{{ $episode->firewall->site->name }} / {{ $episode->firewall->name }}</a></td>
                        <td>{{ $episode->originGateway?->name ?? $episode->origin_ip }}</td>
                        <td>@foreach($episode->path ?? [] as $step)<span class="badge text-bg-warning">{{ $step['name'] ?? $step['ip'] }}</span> @endforeach</td>
                        <td><x-dt :value="$episode->started_at" /></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-success"><i class="fa-solid fa-check"></i> {{ __('No active failover') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-card>
        <x-card :title="__('Current default gateways')" icon="route" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Firewall') }}</th><th>{{ __('Gateway') }}</th><th>{{ __('IP') }}</th><th>{{ __('Since') }}</th></tr></thead>
                <tbody>
                @forelse($defaultGateways as $gw)
                    <tr>
                        <td>{{ $gw->firewall->site->name }} / {{ $gw->firewall->name }}</td>
                        <td><a href="{{ route('gateways.show', $gw) }}">{{ $gw->label() }}</a> <x-state :value="$gw->state" /></td>
                        <td><code>{{ $gw->gateway_ip }}</code></td>
                        <td><x-dt :value="$gw->default_route_since" /></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-body-secondary">{{ __('No routing data yet') }}</td></tr>
                @endforelse
                </tbody>
            </table>
            <div class="card-footer small text-body-secondary">{{ __('A default route shows the configured route; it does not prove that traffic flows through this gateway.') }}</div>
        </x-card>
    </div>
    <div class="col-xl-6">
        <x-card :title="__('Recent events')" icon="list" :flush="true">
            <x-slot:actions><a class="btn btn-sm btn-outline-secondary" href="{{ route('events.index') }}">{{ __('All events') }}</a></x-slot:actions>
            @include('events.table', ['events' => $events, 'compact' => true])
        </x-card>
    </div>
</div>
@endsection
