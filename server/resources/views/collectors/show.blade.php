@extends('layouts.app')
@section('title', __('Collector').' '.$collector->name)
@section('content')
@php($fmt = \App\Support\Format::class)
@if($registrationToken)
    <div class="alert alert-warning">
        <strong><i class="fa-solid fa-key"></i> {{ __('Registration token (shown only once)') }}:</strong>
        <code id="reg-token" class="d-block my-2 user-select-all">{{ $registrationToken }}</code>
        <button type="button" class="btn btn-sm btn-outline-dark" data-copy="#reg-token"><i class="fa-solid fa-copy"></i> {{ __('Copy') }}</button>
        <span class="small ms-2">{{ __('Valid for :h hours, usable once.', ['h' => config('ogm.collector.registration_token_ttl_hours')]) }}</span>
    </div>
@endif
<div class="d-flex flex-wrap gap-2 mb-3">
    <x-state :value="$collector->status === 'active' ? $collector->connectivity : $collector->status" />
    <span class="ms-auto"></span>
    @can('collectors.manage')
        <a href="{{ route('collectors.edit', $collector) }}" class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-pen"></i> {{ __('Edit') }}</a>
        <form method="POST" action="{{ route('collectors.token', $collector) }}" data-confirm="{{ __('Issue a new registration token? The collector will be re-registered on next start with this token.') }}">@csrf<button class="btn btn-sm btn-outline-primary"><i class="fa-solid fa-key"></i> {{ __('New registration token') }}</button></form>
        <form method="POST" action="{{ route('collectors.rotate', $collector) }}">@csrf<button class="btn btn-sm btn-outline-primary" @disabled($collector->status !== 'active')><i class="fa-solid fa-rotate"></i> {{ __('Rotate credentials') }}</button></form>
        <form method="POST" action="{{ route('collectors.toggle', $collector) }}">@csrf<button class="btn btn-sm btn-outline-warning">{{ $collector->status === 'disabled' ? __('Enable') : __('Disable') }}</button></form>
        <form method="POST" action="{{ route('collectors.revoke', $collector) }}" data-confirm="{{ __('Revoke all credentials? The collector can no longer deliver data.') }}">@csrf<button class="btn btn-sm btn-outline-danger"><i class="fa-solid fa-ban"></i> {{ __('Revoke') }}</button></form>
        <x-delete-button :action="route('collectors.destroy', $collector)" :confirm="__('Delete collector? Assigned firewalls are switched to direct mode.')" />
    @endcan
</div>
<div class="row g-3">
    <div class="col-xl-4">
        <x-card :title="__('Collector')" icon="satellite-dish">
            <dl class="row mb-0 small">
                <dt class="col-6">{{ __('Customer / Site') }}</dt><dd class="col-6">{{ $collector->customer->name }} / {{ $collector->site->name }}</dd>
                <dt class="col-6">UUID</dt><dd class="col-6"><code class="small">{{ $collector->uuid }}</code></dd>
                <dt class="col-6">{{ __('Version / architecture') }}</dt><dd class="col-6">{{ $collector->version ?? '–' }} / {{ $collector->architecture ?? '–' }} (Prot. {{ $collector->protocol_version ?? '–' }})</dd>
                <dt class="col-6">{{ __('Hostname') }}</dt><dd class="col-6">{{ $collector->hostname ?? '–' }}</dd>
                <dt class="col-6">{{ __('Registered') }}</dt><dd class="col-6"><x-dt :value="$collector->registered_at" /></dd>
                <dt class="col-6">{{ __('Last heartbeat') }}</dt><dd class="col-6"><x-dt :value="$collector->last_heartbeat_at" /></dd>
                <dt class="col-6">{{ __('Last synchronization') }}</dt><dd class="col-6"><x-dt :value="$collector->last_sync_at" /></dd>
                <dt class="col-6">{{ __('Uptime') }}</dt><dd class="col-6">{{ $fmt::duration($collector->uptime_seconds) }}</dd>
                <dt class="col-6">{{ __('Health') }}</dt><dd class="col-6">{{ $collector->health ?? '–' }}</dd>
                <dt class="col-6">{{ __('Clock skew') }}</dt><dd class="col-6">{{ $collector->clock_skew_ms !== null ? $collector->clock_skew_ms.' ms' : '–' }} @if(abs((int) $collector->clock_skew_ms) > 5000)<span class="badge text-bg-warning">{{ __('check NTP') }}</span>@endif</dd>
                <dt class="col-6">{{ __('Pending records') }}</dt><dd class="col-6">{{ number_format($collector->pending_records) }}</dd>
                <dt class="col-6">{{ __('Oldest pending') }}</dt><dd class="col-6"><x-dt :value="$collector->oldest_pending_at" /></dd>
                <dt class="col-6">{{ __('Buffer size') }}</dt><dd class="col-6">{{ $fmt::bytes($collector->buffer_bytes) }} / {{ $collector->buffer_max_mb }} MiB</dd>
                <dt class="col-6">{{ __('Free disk') }}</dt><dd class="col-6">{{ $fmt::bytes($collector->free_disk_bytes) }}</dd>
                <dt class="col-6">{{ __('Configuration version') }}</dt><dd class="col-6">{{ $collector->applied_config_version ?? '–' }} / {{ $collector->config_version }} @if($collector->applied_config_version !== null && $collector->applied_config_version < $collector->config_version)<span class="badge text-bg-warning">{{ __('outdated') }}</span>@endif</dd>
                <dt class="col-6">{{ __('Rotation requested') }}</dt><dd class="col-6">{{ $collector->rotation_requested ? __('yes') : __('no') }}</dd>
            </dl>
            @if($collector->health_details)<pre class="ogm-code mt-2 mb-0">{{ json_encode($collector->health_details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>@endif
        </x-card>
        <x-card :title="__('Credentials')" icon="key" :flush="true">
            <table class="table table-sm mb-0"><thead><tr><th>{{ __('Type') }}</th><th>{{ __('Prefix') }}</th><th>{{ __('Created') }}</th><th>{{ __('Status') }}</th></tr></thead>
                <tbody>@foreach($credentials as $cr)<tr><td>{{ $cr->type }}</td><td><code>{{ $cr->token_prefix }}…</code></td><td><x-dt :value="$cr->created_at" /></td>
                    <td>@if($cr->revoked_at)<span class="badge text-bg-secondary">{{ __('revoked') }}</span>@elseif($cr->used_at && $cr->type === 'registration')<span class="badge text-bg-secondary">{{ __('used') }}</span>@elseif($cr->expires_at && $cr->expires_at->isPast())<span class="badge text-bg-secondary">{{ __('expired') }}</span>@else<span class="badge text-bg-success">{{ __('valid') }}</span>@endif</td></tr>@endforeach</tbody></table>
        </x-card>
    </div>
    <div class="col-xl-8">
        <x-card :title="__('Assigned firewalls')" icon="shield-halved" :flush="true">
            <table class="table table-sm mb-0"><thead><tr><th>{{ __('Firewall') }}</th><th>{{ __('Mode') }}</th><th>{{ __('Reachability') }}</th><th>{{ __('Last data') }}</th><th>{{ __('Last synchronization') }}</th></tr></thead>
                <tbody>@forelse($collector->firewalls as $fw)<tr><td><a href="{{ route('firewalls.show', $fw) }}">{{ $fw->site->name }} / {{ $fw->name }}</a></td><td>{{ __('mode.'.$fw->monitoring_mode) }}</td><td><x-state :value="$fw->reachability" /></td><td><x-dt :value="$fw->last_data_at" /></td><td><x-dt :value="$fw->last_sync_at" /></td></tr>@empty<tr><td colspan="5" class="text-body-secondary">{{ __('No firewalls assigned. Assign firewalls in the firewall settings (mode: collector).') }}</td></tr>@endforelse</tbody></table>
        </x-card>
        <x-card :title="__('Docker Compose')" icon="cube">
            <x-slot:actions><button type="button" class="btn btn-sm btn-outline-secondary" data-copy="#compose"><i class="fa-solid fa-copy"></i> {{ __('Copy') }}</button></x-slot:actions>
            <pre class="ogm-code mb-0" id="compose">{{ $compose }}</pre>
        </x-card>
        <div class="row g-3">
            <div class="col-lg-6">
                <x-card :title="__('Recent batches')" icon="boxes-stacked" :flush="true">
                    <table class="table table-sm mb-0"><thead><tr><th>{{ __('Received') }}</th><th class="text-end">{{ __('Records') }}</th><th class="text-end">{{ __('New') }}</th><th class="text-end">{{ __('Dup.') }}</th><th class="text-end">{{ __('Rej.') }}</th><th>{{ __('Status') }}</th></tr></thead>
                        <tbody>@foreach($batches as $b)<tr><td><x-dt :value="$b->received_at" /></td><td class="text-end">{{ $b->record_count }}</td><td class="text-end">{{ $b->accepted }}</td><td class="text-end">{{ $b->duplicates }}</td><td class="text-end">{{ $b->rejected }}</td><td><x-state :value="$b->status === 'processed' ? 'ok' : $b->status" :label="$b->status" /></td></tr>@endforeach</tbody></table>
                </x-card>
            </div>
            <div class="col-lg-6">
                <x-card :title="__('Availability history')" icon="clock-rotate-left" :flush="true">
                    <table class="table table-sm mb-0"><thead><tr><th>{{ __('State') }}</th><th>{{ __('From') }}</th><th>{{ __('To') }}</th></tr></thead>
                        <tbody>@foreach($availability as $a)<tr><td><x-state :value="$a->state" /></td><td><x-dt :value="$a->started_at" /></td><td><x-dt :value="$a->ended_at ?? $a->last_observed_at" /></td></tr>@endforeach</tbody></table>
                </x-card>
            </div>
        </div>
        <x-card :title="__('Data gaps')" icon="chart-gantt" :flush="true">@include('partials.gaps', ['gaps' => $gaps])</x-card>
        <x-card :title="__('Configuration versions')" icon="code-branch" :flush="true">
            <table class="table table-sm mb-0"><thead><tr><th>{{ __('Version') }}</th><th>{{ __('Created') }}</th><th>{{ __('Delivered') }}</th><th>Hash</th></tr></thead>
                <tbody>@foreach($configurations as $cfg)<tr><td>{{ $cfg->version }}</td><td><x-dt :value="$cfg->created_at" /></td><td><x-dt :value="$cfg->delivered_at" /></td><td><code>{{ substr($cfg->config_hash, 0, 12) }}</code></td></tr>@endforeach</tbody></table>
        </x-card>
    </div>
</div>
@endsection
