@extends('layouts.app')
@section('title', $gateway->firewall->name.' / '.$gateway->label())
@section('content')
@php($fmt = \App\Support\Format::class)
<div class="mb-3">
    @foreach(\App\Http\Controllers\Web\StatisticsController::PRESETS as $r)
        @continue($r === 'custom')
        <a href="{{ route('gateways.show', [$gateway, 'range' => $r]) }}" class="btn btn-sm {{ $range === $r ? 'btn-primary' : 'btn-outline-primary' }}">{{ __('range.'.$r) }}</a>
    @endforeach
    <span class="small text-body-secondary ms-2"><x-dt :value="$from" /> – <x-dt :value="$to" /></span>
</div>
<div class="row g-3">
    <div class="col-xl-4">
        <x-card :title="__('Status')" icon="network-wired">
            <x-slot:actions><x-state :value="$gateway->state" /></x-slot:actions>
            <dl class="row mb-0 small">
                <dt class="col-6">{{ __('Original status') }}</dt><dd class="col-6">{{ $gateway->raw_status ?? '–' }} {{ $gateway->raw_status_translated }}</dd>
                <dt class="col-6">{{ __('Priority') }}</dt><dd class="col-6">{{ $gateway->priority ?? '–' }}</dd>
                <dt class="col-6">{{ __('Interface') }}</dt><dd class="col-6">{{ $gateway->interface_description }} {{ $gateway->interface }} {{ $gateway->device }}</dd>
                <dt class="col-6">{{ __('Address family') }}</dt><dd class="col-6">{{ $gateway->address_family }}</dd>
                <dt class="col-6">{{ __('Gateway IP') }}</dt><dd class="col-6"><code>{{ $gateway->gateway_ip }}</code>@if($gateway->is_dynamic) (dyn)@endif</dd>
                <dt class="col-6">{{ __('Monitor IP') }}</dt><dd class="col-6"><code>{{ $gateway->monitor_ip }}</code></dd>
                <dt class="col-6">{{ __('Monitoring') }}</dt><dd class="col-6">{{ $gateway->monitoring_disabled ? __('disabled') : __('enabled') }}</dd>
                <dt class="col-6">{{ __('Upstream / default candidate') }}</dt><dd class="col-6">{{ $gateway->is_upstream ? __('yes') : __('no') }} / {{ $gateway->is_default_candidate ? __('yes') : __('no') }}</dd>
                <dt class="col-6">{{ __('Current default route') }}</dt><dd class="col-6">{{ $gateway->is_default_route ? __('yes') : __('no') }} @if($gateway->default_route_since)(<x-dt :value="$gateway->default_route_since" />)@endif</dd>
                <dt class="col-6">RTT / RTTd / {{ __('Loss') }}</dt><dd class="col-6">{{ $fmt::num($gateway->rtt_ms, 1, 'ms') }} / {{ $fmt::num($gateway->rttd_ms, 1, 'ms') }} / {{ $fmt::pct($gateway->loss_pct, 1) }}</dd>
                <dt class="col-6">{{ __('Last measurement') }}</dt><dd class="col-6"><x-dt :value="$gateway->last_measured_at" /></dd>
                <dt class="col-6">{{ __('Last state change') }}</dt><dd class="col-6"><x-dt :value="$gateway->last_state_change_at" /></dd>
                <dt class="col-6">UUID</dt><dd class="col-6"><code class="small">{{ $gateway->uuid ?? '–' }}</code></dd>
                <dt class="col-6">{{ __('Groups') }}</dt><dd class="col-6">@foreach($gateway->groupMemberships as $m)<a href="{{ route('groups.show', $m->group) }}">{{ $m->group->name }}</a> (Tier {{ $m->tier }})<br>@endforeach</dd>
            </dl>
            @can('firewalls.manage')
            <form method="POST" action="{{ route('gateways.update', $gateway) }}" class="row g-2 mt-2">
                @csrf @method('PUT')
                <div class="col-6"><select name="connection_type" class="form-select form-select-sm"><option value="">{{ __('Connection type') }}</option>@foreach(\App\Models\Gateway::CONNECTION_TYPES as $t)<option value="{{ $t }}" @selected($gateway->connection_type === $t)>{{ __('conn.'.$t) }}</option>@endforeach</select></div>
                <div class="col-6"><input name="display_label" class="form-control form-control-sm" placeholder="{{ __('Display label') }}" value="{{ $gateway->display_label }}"></div>
                <div class="col-12"><button class="btn btn-sm btn-primary">{{ __('Save') }}</button></div>
            </form>
            @endcan
        </x-card>
        <x-card :title="__('Thresholds')" icon="sliders" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Parameter') }}</th><th>{{ __('Configured') }}</th><th>{{ __('Effective') }}</th></tr></thead>
                <tbody>@foreach(($gateway->thresholds['effective'] ?? []) as $k => $v)<tr><td>{{ __('threshold.'.$k) }}</td><td>{{ $gateway->thresholds['configured'][$k] ?? __('default') }}</td><td>{{ $v ?? '–' }}</td></tr>@endforeach</tbody>
            </table>
        </x-card>
    </div>
    <div class="col-xl-8">
        <div class="row row-cols-2 row-cols-md-4 g-3 mb-3">
            <x-kpi :label="__('Availability')" :value="$fmt::pct($stats['availability_pct'], 3)" icon="circle-check" :variant="($stats['availability_pct'] ?? 0) >= 99.9 ? 'success' : 'warning'" />
            <x-kpi :label="__('Data coverage')" :value="$fmt::pct($stats['coverage_pct'])" icon="database" :variant="($stats['coverage_pct'] ?? 0) >= 99 ? 'success' : 'warning'" />
            <x-kpi :label="__('Outages')" :value="$stats['outage_count'].' / '.$fmt::duration($stats['outage_seconds'])" icon="plug-circle-xmark" :variant="$stats['outage_count'] ? 'danger' : 'success'" />
            <x-kpi :label="__('Avg. RTT / loss')" :value="$fmt::num($stats['rtt_avg_ms'], 1, 'ms').' / '.$fmt::pct($stats['loss_avg_pct'], 1)" icon="stopwatch" />
        </div>
        <x-card :title="__('Measurements')" icon="chart-line">
            <div class="chart-container"><canvas data-src="{{ route('gateways.chart', ['gateway' => $gateway, 'range' => $range, 'from' => request('from'), 'to' => request('to')]) }}"></canvas></div>
        </x-card>
        <x-card :title="__('Status timeline')" icon="bars-progress">
            @php($span = max(1, $to->getTimestamp() - $from->getTimestamp()))
            <div class="ogm-timeline mb-2">
                @php($cursor = $from->getTimestamp())
                @foreach($timeline as $seg)
                    @php($s = max($seg->started_at->getTimestamp(), $from->getTimestamp()))
                    @php($e = min(($seg->ended_at ?? $seg->last_observed_at)->getTimestamp(), $to->getTimestamp()))
                    @if($s > $cursor)<span style="width: {{ 100 * ($s - $cursor) / $span }}%" title="{{ __('unknown') }}"></span>@endif
                    @if($e > $s)<span class="bg-{{ $fmt::stateClass($seg->state) }}" style="width: {{ 100 * ($e - $s) / $span }}%" title="{{ __('state.'.$seg->state) }}: {{ $fmt::dt($seg->started_at) }} – {{ $fmt::dt($seg->ended_at ?? $seg->last_observed_at) }}"></span>@php($cursor = $e)@endif
                @endforeach
            </div>
            <div class="small text-body-secondary">{{ __('Hatched = no data (unknown). Known: :k, down: :d, degraded: :g, maintenance: :m', ['k' => $fmt::duration($stats['known_seconds']), 'd' => $fmt::duration($stats['down_seconds']), 'g' => $fmt::duration($stats['degraded_seconds']), 'm' => $fmt::duration($stats['maintenance_seconds'])]) }}</div>
        </x-card>
        <x-card :title="__('Outages')" icon="plug-circle-xmark" :flush="true">
            <x-slot:actions><small>{{ __('Total') }}: {{ $allTime->total ?? 0 }} · {{ __('Total duration') }}: {{ $fmt::duration((int) ($allTime->seconds ?? 0)) }} · {{ __('Longest') }}: {{ $fmt::duration($allTime->longest !== null ? (int) $allTime->longest : null) }}</small></x-slot:actions>
            @include('outages.table', ['outages' => $outages, 'compact' => true, 'showGateway' => false])
        </x-card>
        <x-card :title="__('Configuration history')" icon="clock-rotate-left" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Valid from') }}</th><th>{{ __('Valid to') }}</th><th>{{ __('Changes') }}</th></tr></thead>
                <tbody>
                @foreach($configHistory as $snap)
                    <tr><td><x-dt :value="$snap->valid_from" /></td><td><x-dt :value="$snap->valid_to" /></td>
                        <td class="small">@if($snap->changes)@foreach($snap->changes as $field => $c)<div><strong>{{ $field }}</strong>: <code>{{ is_scalar($c['old']) || $c['old'] === null ? var_export($c['old'], true) : json_encode($c['old']) }}</code> → <code>{{ is_scalar($c['new']) || $c['new'] === null ? var_export($c['new'], true) : json_encode($c['new']) }}</code></div>@endforeach @else {{ __('initial') }} @endif</td></tr>
                @endforeach
                </tbody>
            </table>
        </x-card>
        <x-card :title="__('Address history')" icon="address-book" :flush="true">
            <table class="table table-sm mb-0"><thead><tr><th>{{ __('Kind') }}</th><th>{{ __('Value') }}</th><th>{{ __('First seen') }}</th><th>{{ __('Last seen') }}</th></tr></thead>
                <tbody>@foreach($gateway->addresses->sortByDesc('last_seen_at') as $a)<tr><td>{{ __('addr.'.$a->kind) }}</td><td><code>{{ $a->value }}</code></td><td><x-dt :value="$a->first_seen_at" /></td><td><x-dt :value="$a->last_seen_at" /></td></tr>@endforeach</tbody></table>
        </x-card>
    </div>
</div>
@endsection
