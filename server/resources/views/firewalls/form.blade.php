@extends('layouts.app')
@section('title', $firewall->exists ? __('Edit firewall') : __('New firewall'))
@section('content')
<form method="POST" action="{{ $firewall->exists ? route('firewalls.update', $firewall) : route('firewalls.store') }}" autocomplete="off">
    @csrf @if($firewall->exists) @method('PUT') @endif
    <div class="row g-3">
        <div class="col-xl-6">
            <x-card :title="__('General')" icon="shield-halved">
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">{{ __('Site') }} <span class="text-danger">*</span></label>
                        <select name="site_id" class="form-select" required>
                            @foreach($sites as $site)<option value="{{ $site->id }}" @selected((int) old('site_id', $firewall->site_id) === $site->id)>{{ $site->customer->name }} / {{ $site->name }}</option>@endforeach
                        </select>
                    </div>
                    <x-field name="name" :label="__('Name')" :value="$firewall->name" required />
                    <x-field name="hostname" :label="__('Hostname')" :value="$firewall->hostname" />
                    <x-field name="base_url" :label="__('API base URL')" type="url" :value="$firewall->base_url" required :help="__('e.g. https://10.0.0.1:443 – reachable from the server (direct) or the collector')" />
                    <x-field name="timezone" :label="__('Time zone of the firewall')" :value="$firewall->timezone" :help="__('Used to interpret log timestamps; empty = site time zone')" />
                    <x-field name="timeout_seconds" :label="__('Timeout (s)')" type="number" min="2" max="120" :value="$firewall->timeout_seconds" required />
                    <x-field name="description" :label="__('Description')" type="textarea" :value="$firewall->description" col="col-12" />
                    <x-check name="is_enabled" :label="__('Monitoring enabled')" :checked="$firewall->is_enabled" />
                    <x-check name="maintenance_mode" :label="__('Maintenance mode')" :checked="$firewall->maintenance_mode" />
                </div>
            </x-card>
            <x-card :title="__('Monitoring mode')" icon="satellite-dish">
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">{{ __('Mode') }}</label>
                        <select name="monitoring_mode" class="form-select">
                            @foreach(['direct', 'collector'] as $mode)<option value="{{ $mode }}" @selected(old('monitoring_mode', $firewall->monitoring_mode) === $mode)>{{ __('mode.'.$mode) }}</option>@endforeach
                        </select>
                    </div>
                    <div class="col-md-6 mb-3" data-show-when="monitoring_mode=collector">
                        <label class="form-label">{{ __('Collector') }}</label>
                        <select name="collector_id" class="form-select">
                            <option value="">–</option>
                            @foreach($collectors as $c)<option value="{{ $c->id }}" @selected((int) old('collector_id', $firewall->collector_id) === $c->id)>{{ $c->site->name }} / {{ $c->name }}</option>@endforeach
                        </select>
                    </div>
                    <div class="col-12" data-show-when="monitoring_mode=collector">
                        <x-check name="allow_parallel_collection" col="col-12" :label="__('Additionally poll directly from the server (parallel collection, deduplicated)')" :checked="$firewall->allow_parallel_collection" />
                    </div>
                </div>
                <p class="small text-body-secondary mb-0">{{ __('By default exactly one instance collects data per firewall.') }}</p>
            </x-card>
        </div>
        <div class="col-xl-6">
            <x-card :title="__('API access')" icon="key">
                @if($canCredentials)
                    <div class="row">
                        <x-field name="api_key" :label="__('API key')" type="password" :required="! $firewall->exists" autocomplete="new-password" :help="$firewall->exists ? __('Leave empty to keep the stored value') : null" />
                        <x-field name="api_secret" :label="__('API secret')" type="password" :required="! $firewall->exists" autocomplete="new-password" :help="$firewall->exists ? __('Leave empty to keep the stored value') : null" />
                    </div>
                    <p class="small text-body-secondary">{{ __('Use a dedicated read-only API user (see documentation: minimal privileges). Credentials are stored encrypted.') }}</p>
                @else
                    <p class="text-body-secondary">{{ __('You are not allowed to change API credentials.') }}</p>
                @endif
                <div class="row">
                    <x-check name="verify_tls" :label="__('Verify TLS certificate')" :checked="$firewall->verify_tls" />
                    <x-check name="allow_insecure_tls" :label="__('Allow insecure TLS (no verification)')" :checked="$firewall->allow_insecure_tls" :help="__('Only effective when verification is disabled. Not recommended.')" />
                    @if($canCredentials)
                        <x-field name="ca_certificate" :label="__('Custom CA certificate (PEM)')" type="textarea" :value="$firewall->ca_certificate" col="col-12" />
                    @endif
                </div>
                @if($firewall->exists && ! $firewall->verify_tls)
                    <div class="alert alert-warning mb-0"><i class="fa-solid fa-triangle-exclamation"></i> {{ __('TLS verification is disabled for this firewall.') }}</div>
                @endif
            </x-card>
            <x-card :title="__('Intervals (seconds)')" icon="clock">
                <div class="row">
                    @foreach($intervalKeys as $key)
                        <x-field :name="'intervals['.$key.']'" :label="__('capability.'.$key)" type="number" min="10" :value="$firewall->intervals[$key] ?? null" :placeholder="config('ogm.intervals.'.$key)" col="col-md-4" />
                    @endforeach
                </div>
                <p class="small text-body-secondary mb-0">{{ __('Empty = default. Polls are spread over the interval and never run in parallel for the same data type.') }}</p>
            </x-card>
        </div>
    </div>
    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk"></i> {{ __('Save') }}</button>
</form>
@endsection
