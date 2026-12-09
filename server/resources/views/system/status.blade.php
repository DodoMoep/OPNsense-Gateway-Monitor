@extends('layouts.app')
@section('title', __('System status'))
@section('refresh', '60')
@section('content')
@php($d = $diagnostics)
<div class="row g-3">
    <div class="col-xl-6">
        <x-card :title="__('Application')" icon="server">
            <dl class="row mb-0 small">
                <dt class="col-5">{{ __('Version') }}</dt><dd class="col-7">{{ $d['version'] }} (PHP {{ $d['php'] }}, {{ $d['environment'] }})</dd>
                @foreach($d['readiness']['checks'] as $check => $result)<dt class="col-5">{{ ucfirst($check) }}</dt><dd class="col-7"><x-state :value="$result === 'ok' ? 'ok' : 'failed'" :label="$result" /></dd>@endforeach
                <dt class="col-5">{{ __('Scheduler') }}</dt><dd class="col-7"><x-state :value="$d['scheduler_ok'] ? 'ok' : 'failed'" :label="$d['scheduler_ok'] ? 'OK' : __('not running')" /> {{ $d['scheduler_last_run'] }}</dd>
                <dt class="col-5">{{ __('Queues') }}</dt><dd class="col-7">@foreach($d['queue_sizes'] as $q => $n){{ $q }}: {{ $n ?? '?' }}<br>@endforeach</dd>
                <dt class="col-5">{{ __('Failed jobs') }}</dt><dd class="col-7">{{ $d['failed_jobs'] }}</dd>
                <dt class="col-5">{{ __('Database size') }}</dt><dd class="col-7">{{ \App\Support\Format::bytes($d['database_size_bytes']) }}</dd>
                <dt class="col-5">{{ __('Last poll') }}</dt><dd class="col-7">{{ $d['last_poll'] ?? '–' }}</dd>
                <dt class="col-5">{{ __('Last collector sync') }}</dt><dd class="col-7">{{ $d['last_collector_sync'] ?? '–' }}</dd>
                <dt class="col-5">{{ __('Last aggregation') }}</dt><dd class="col-7">{{ $d['last_aggregation']?->finished_at ?? '–' }} {{ $d['last_aggregation']?->status }}</dd>
                <dt class="col-5">{{ __('Last cleanup') }}</dt><dd class="col-7">{{ $d['last_retention']?->finished_at ?? '–' }} {{ $d['last_retention']?->status }}</dd>
            </dl>
        </x-card>
    </div>
    <div class="col-xl-6">
        <x-card :title="__('Data volume')" icon="database" :flush="true">
            <table class="table table-sm mb-0"><tbody>@foreach($d['counts'] as $k => $v)<tr><td>{{ $k }}</td><td class="text-end">{{ number_format($v) }}</td></tr>@endforeach</tbody></table>
        </x-card>
        <x-card :title="__('Collector versions')" icon="satellite-dish" :flush="true">
            <table class="table table-sm mb-0"><thead><tr><th>{{ __('Version') }}</th><th>{{ __('Protocol') }}</th><th class="text-end">{{ __('Count') }}</th><th>{{ __('Compatible') }}</th></tr></thead>
                <tbody>@forelse($d['collector_versions'] as $v)<tr><td>{{ $v['version'] }}</td><td>{{ $v['protocol_version'] }}</td><td class="text-end">{{ $v['total'] }}</td><td>@if($v['compatible'])<i class="fa-solid fa-check text-success"></i>@else<span class="badge text-bg-danger">{{ __('incompatible') }}</span>@endif</td></tr>@empty<tr><td colspan="4" class="text-body-secondary">–</td></tr>@endforelse</tbody></table>
        </x-card>
        <p class="small text-body-secondary">{{ __('Public endpoints: /health/live (liveness) and /health/ready (readiness) without details. External monitoring of this server: see Zabbix template.') }}</p>
    </div>
</div>
@endsection
