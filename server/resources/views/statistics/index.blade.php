@extends('layouts.app')
@section('title', __('Statistics'))
@section('content')
@php($fmt = \App\Support\Format::class)
<form method="GET" class="row g-2 align-items-end mb-3">
    <div class="col-auto">
        <label class="form-label small">{{ __('Period') }}</label>
        <select name="range" class="form-select form-select-sm">@foreach($presets as $p)<option value="{{ $p }}" @selected($preset === $p)>{{ __('range.'.$p) }}</option>@endforeach</select>
    </div>
    <div class="col-auto" data-show-when="range=custom"><label class="form-label small">{{ __('From') }}</label><input type="datetime-local" name="from" class="form-control form-control-sm" value="{{ request('from') }}"></div>
    <div class="col-auto" data-show-when="range=custom"><label class="form-label small">{{ __('To') }}</label><input type="datetime-local" name="to" class="form-control form-control-sm" value="{{ request('to') }}"></div>
    <div class="col-auto">
        <label class="form-label small">{{ __('Customer') }}</label>
        <select name="customer" class="form-select form-select-sm"><option value="">{{ __('All customers') }}</option>@foreach($customers as $c)<option value="{{ $c->id }}" @selected((int) request('customer') === $c->id)>{{ $c->name }}</option>@endforeach</select>
    </div>
    <div class="col-auto"><button class="btn btn-sm btn-primary">{{ __('Apply') }}</button></div>
    @can('statistics.export')<div class="col-auto"><a class="btn btn-sm btn-outline-secondary" href="{{ route('statistics.export', request()->query()) }}"><i class="fa-solid fa-file-csv"></i> CSV</a></div>@endcan
    <div class="col-auto small text-body-secondary"><x-dt :value="$from" /> – <x-dt :value="$to" /></div>
</form>
<x-card :title="__('Gateways')" icon="network-wired" :flush="true">
    <div class="table-responsive">
    <table class="table table-sm table-hover mb-0" data-datatable>
        <thead><tr><th>{{ __('Customer / Site / Firewall') }}</th><th>{{ __('Gateway') }}</th><th class="text-end">{{ __('Availability') }}</th><th class="text-end">{{ __('Coverage') }}</th><th class="text-end">{{ __('Unknown') }}</th><th class="text-end">{{ __('Outages') }}</th><th class="text-end">{{ __('Outage time') }}</th><th class="text-end">{{ __('Avg / max outage') }}</th><th class="text-end">{{ __('Avg / max RTT') }}</th><th class="text-end">{{ __('Avg loss') }}</th><th class="text-end">{{ __('Failover / failback') }}</th><th class="text-end">{{ __('As replacement route') }}</th><th class="text-end">{{ __('Maintenance') }}</th></tr></thead>
        <tbody>
        @foreach($rows as $row)
            @php($g = $row['gateway'])
            @php($s = $row['stats'])
            <tr>
                <td>{{ $g->firewall->customer->name }} / {{ $g->firewall->site->name }} / {{ $g->firewall->name }}</td>
                <td><a href="{{ route('gateways.show', [$g, 'range' => $preset, 'from' => request('from'), 'to' => request('to')]) }}">{{ $g->label() }}</a></td>
                <td class="text-end" data-order="{{ $s['availability_pct'] ?? -1 }}">{{ $fmt::pct($s['availability_pct'], 3) }}</td>
                <td class="text-end" data-order="{{ $s['coverage_pct'] ?? -1 }}">{{ $fmt::pct($s['coverage_pct']) }}</td>
                <td class="text-end" data-order="{{ $s['unknown_seconds'] }}">{{ $fmt::duration($s['unknown_seconds']) }}</td>
                <td class="text-end">{{ $s['outage_count'] }}</td>
                <td class="text-end" data-order="{{ $s['outage_seconds'] }}">{{ $fmt::duration($s['outage_seconds']) }}</td>
                <td class="text-end">{{ $fmt::duration($s['outage_avg_seconds']) }} / {{ $fmt::duration($s['outage_max_seconds'] ?: null) }}</td>
                <td class="text-end">{{ $fmt::num($s['rtt_avg_ms'], 1) }} / {{ $fmt::num($s['rtt_max_ms'], 1) }} ms</td>
                <td class="text-end">{{ $fmt::pct($s['loss_avg_pct']) }}</td>
                <td class="text-end">{{ $s['failover_count'] }} / {{ $s['failback_count'] }}</td>
                <td class="text-end" data-order="{{ $s['replacement_route_seconds'] }}">{{ $fmt::duration($s['replacement_route_seconds']) }}</td>
                <td class="text-end">{{ $fmt::duration($s['maintenance_seconds']) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
</x-card>
<x-card :title="__('Firewall reachability')" icon="shield-halved" :flush="true">
    <table class="table table-sm mb-0" data-datatable>
        <thead><tr><th>{{ __('Firewall') }}</th><th class="text-end">{{ __('Reachable') }}</th><th class="text-end">{{ __('Coverage') }}</th><th class="text-end">{{ __('Unreachable time') }}</th></tr></thead>
        <tbody>@foreach($firewallAvailability as $fa)<tr><td>{{ $fa['firewall']->site->name }} / {{ $fa['firewall']->name }}</td><td class="text-end">{{ $fmt::pct($fa['reachable_pct'], 3) }}</td><td class="text-end">{{ $fmt::pct($fa['coverage_pct']) }}</td><td class="text-end">{{ $fmt::duration($fa['unreachable_seconds']) }}</td></tr>@endforeach</tbody>
    </table>
</x-card>
<div class="alert alert-light border small">{{ __('Availability = (known time − outage time) / known time. Periods without data are not counted as available; they reduce the data coverage. Maintenance windows marked as SLA exclusion are removed from the calculation.') }}</div>
@endsection
