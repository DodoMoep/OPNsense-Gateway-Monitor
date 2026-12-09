@extends('layouts.app')
@section('title', $profile->exists ? __('Edit sending profile') : __('New sending profile'))
@section('content')
@include('notifications._nav')
@php
    $method = old('method', $profile->method);
    $v = fn (string $group, string $key, $default = '') => old($group.'.'.$key, $method === $group ? ($config[$key] ?? $default) : $default);
    $isSet = fn (string $key) => $profile->exists && $profile->hasSecret($key);
@endphp
<form method="POST" action="{{ $profile->exists ? route('notifications.profiles.update', $profile) : route('notifications.profiles.store') }}" data-method-form>
    @csrf @if($profile->exists) @method('PUT') @endif
    <div class="row g-3">
        <div class="col-xl-5">
            <x-card :title="__('Profile')" icon="paper-plane">
                <div class="row">
                    <x-field name="name" :label="__('Name')" :value="$profile->name" :required="true" />
                    <div class="col-md-6 mb-3"><label class="form-label">{{ __('Method') }}</label>
                        <select name="method" class="form-select" data-method-select>
                            @foreach(['smtp' => 'SMTP', 'graph' => 'Microsoft Graph (Microsoft 365)', 'webhook' => 'HTTP Webhook'] as $m => $label)
                                <option value="{{ $m }}" @selected($method === $m)>{{ $label }}</option>
                            @endforeach
                        </select></div>
                    <x-field name="description" :label="__('Description')" type="textarea" :value="$profile->description" col="col-12" />
                    <div class="col-md-6 mb-3"><label class="form-label">{{ __('Customer') }}</label>
                        <select name="customer_id" class="form-select" @if($profile->exists && !$unrestricted) disabled @endif>
                            @if($unrestricted)<option value="">{{ __('global') }}</option>@endif
                            @foreach($customers as $c)<option value="{{ $c->id }}" @selected((string) old('customer_id', $profile->customer_id) === (string) $c->id)>{{ $c->name }}</option>@endforeach
                        </select></div>
                    <x-field name="rate_limit_per_minute" :label="__('Rate limit (messages/min)')" type="number" :value="$profile->rate_limit_per_minute" min="1" :help="__('empty = :n', ['n' => config('ogm.notifications.rate_limit_per_minute')])" />
                    <x-check name="is_enabled" :label="__('Enabled')" :checked="$profile->is_enabled ?? true" />
                    <x-check name="is_default" :label="__('Default profile for its scope')" :checked="$profile->is_default" />
                    <div class="col-12 mb-3"><label class="form-label">{{ __('Fallback profile') }}</label>
                        <select name="fallback_profile_id" class="form-select"><option value="">{{ __('none') }}</option>
                            @foreach($fallbacks as $f)<option value="{{ $f->id }}" @selected((string) old('fallback_profile_id', $profile->fallback_profile_id) === (string) $f->id)>{{ $f->name }} ({{ $f->method }})</option>@endforeach
                        </select>
                        <div class="form-text">{{ __('Only used after a definite failure of this profile, never after an unclear send.') }}</div>
                        @error('fallback_profile_id')<div class="text-danger small">{{ $message }}</div>@enderror</div>
                </div>
            </x-card>
            <x-card :title="__('Sender')" icon="at" data-for-method="smtp graph">
                <div class="row">
                    <x-field name="from_address" :label="__('Sender address')" type="email" :value="$profile->from_address" :help="__('SMTP: envelope and From. Graph: the sending mailbox is used.')" />
                    <x-field name="from_name" :label="__('Sender name')" :value="$profile->from_name" />
                    <x-field name="reply_to" :label="__('Reply-To')" type="email" :value="$profile->reply_to" />
                </div>
            </x-card>
        </div>
        <div class="col-xl-7">
            <x-card title="SMTP" icon="server" data-for-method="smtp">
                <div class="row g-2">
                    <div class="col-12"><div class="form-check form-switch">
                        <input type="hidden" name="smtp[use_server_settings]" value="0">
                        <input class="form-check-input" type="checkbox" id="smtp-env" name="smtp[use_server_settings]" value="1" @checked($v('smtp', 'use_server_settings', false))>
                        <label class="form-check-label" for="smtp-env">{{ __('Use the server mail settings (MAIL_* in .env)') }}</label></div></div>
                    <div class="col-md-8"><label class="form-label">{{ __('Host') }}</label><input name="smtp[host]" class="form-control @error('smtp.host') is-invalid @enderror" value="{{ $v('smtp', 'host') }}">@error('smtp.host')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                    <div class="col-md-4"><label class="form-label">{{ __('Port') }}</label><input type="number" name="smtp[port]" class="form-control" value="{{ $v('smtp', 'port', 587) }}"></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Encryption') }}</label>
                        <select name="smtp[encryption]" class="form-select">
                            @foreach(['starttls' => 'STARTTLS (587)', 'tls' => __('Implicit TLS (465)'), 'none' => __('none – unencrypted (internal relays only!)')] as $k => $label)
                                <option value="{{ $k }}" @selected($v('smtp', 'encryption', 'starttls') === $k)>{{ $label }}</option>
                            @endforeach
                        </select></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Timeout (s)') }}</label><input type="number" name="smtp[timeout]" class="form-control" value="{{ $v('smtp', 'timeout', 20) }}"></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Username') }} <span class="small text-body-secondary">({{ __('empty = relay without authentication') }})</span></label><input name="smtp[username]" class="form-control" value="{{ $v('smtp', 'username') }}" autocomplete="off"></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Password') }}</label><input type="password" name="smtp[password]" class="form-control" autocomplete="new-password" placeholder="{{ $isSet('password') ? __('stored – leave empty to keep') : '' }}">
                        @if($isSet('password'))<label class="small"><input type="checkbox" name="smtp_clear_password" value="1"> {{ __('remove stored password') }}</label>@endif</div>
                    <div class="col-12"><div class="form-check form-switch">
                        <input type="hidden" name="smtp[verify_peer]" value="0">
                        <input class="form-check-input" type="checkbox" id="smtp-verify" name="smtp[verify_peer]" value="1" @checked($v('smtp', 'verify_peer', true))>
                        <label class="form-check-label" for="smtp-verify">{{ __('Verify the server certificate') }}</label></div></div>
                    <div class="col-md-6"><label class="form-label">{{ __('EHLO name (optional)') }}</label><input name="smtp[local_domain]" class="form-control" value="{{ $v('smtp', 'local_domain') }}"></div>
                    <div class="col-12"><label class="form-label">{{ __('Own CA certificate (PEM, optional)') }}</label><textarea name="smtp[ca_pem]" class="form-control font-monospace small @error('smtp.ca_pem') is-invalid @enderror" rows="3">{{ $v('smtp', 'ca_pem') }}</textarea>@error('smtp.ca_pem')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                </div>
            </x-card>
            <x-card title="Microsoft Graph" icon="cloud" data-for-method="graph">
                <div class="row g-2">
                    <div class="col-md-6"><label class="form-label">{{ __('Tenant ID') }}</label><input name="graph[tenant_id]" class="form-control @error('graph.tenant_id') is-invalid @enderror" value="{{ $v('graph', 'tenant_id') }}">@error('graph.tenant_id')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                    <div class="col-md-6"><label class="form-label">{{ __('Client ID (application)') }}</label><input name="graph[client_id]" class="form-control @error('graph.client_id') is-invalid @enderror" value="{{ $v('graph', 'client_id') }}"></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Sending mailbox') }}</label><input type="email" name="graph[sender]" class="form-control @error('graph.sender') is-invalid @enderror" value="{{ $v('graph', 'sender') }}" placeholder="monitoring@example.com">@error('graph.sender')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                    <div class="col-md-6"><label class="form-label">{{ __('Authentication') }}</label>
                        <select name="graph[auth]" class="form-select"><option value="secret" @selected($v('graph', 'auth', 'secret') === 'secret')>{{ __('Client secret') }}</option><option value="certificate" @selected($v('graph', 'auth') === 'certificate')>{{ __('Certificate') }}</option></select></div>
                    <div class="col-12"><label class="form-label">{{ __('Client secret') }}</label><input type="password" name="graph[client_secret]" class="form-control" autocomplete="new-password" placeholder="{{ $isSet('client_secret') ? __('stored – leave empty to keep') : '' }}"></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Certificate (PEM, public part)') }}</label><textarea name="graph[certificate]" class="form-control font-monospace small @error('graph.certificate') is-invalid @enderror" rows="3">{{ $v('graph', 'certificate') }}</textarea>@error('graph.certificate')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                    <div class="col-md-6"><label class="form-label">{{ __('Private key (PEM)') }}</label><textarea name="graph[private_key]" class="form-control font-monospace small" rows="3" placeholder="{{ $isSet('private_key') ? __('stored – leave empty to keep') : '' }}"></textarea>
                        <input type="password" name="graph[certificate_password]" class="form-control form-control-sm mt-1" placeholder="{{ __('Key password (optional)') }}" autocomplete="new-password"></div>
                    <div class="col-12"><div class="form-check form-switch">
                        <input type="hidden" name="graph[save_to_sent]" value="0">
                        <input class="form-check-input" type="checkbox" id="graph-sent" name="graph[save_to_sent]" value="1" @checked($v('graph', 'save_to_sent', true))>
                        <label class="form-check-label" for="graph-sent">{{ __('Save to Sent Items') }}</label></div></div>
                    <div class="col-12 form-text">{{ __('Application permission Mail.Send; restrict it to the sending mailbox(es) with Exchange Online application RBAC (see documentation).') }}</div>
                </div>
            </x-card>
            <x-card title="Webhook" icon="link" data-for-method="webhook">
                <div class="row g-2">
                    <div class="col-12"><label class="form-label">URL</label><input type="url" name="webhook[url]" class="form-control @error('webhook.url') is-invalid @enderror" value="{{ $v('webhook', 'url') }}" placeholder="https://hooks.example.com/ogm">@error('webhook.url')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                    <div class="col-12"><label class="form-label">{{ __('Signing secret (HMAC-SHA256, optional)') }}</label><input type="password" name="webhook[secret]" class="form-control" autocomplete="new-password" placeholder="{{ $isSet('secret') ? __('stored – leave empty to keep') : '' }}">
                        @if($isSet('secret'))<label class="small"><input type="checkbox" name="webhook_clear_secret" value="1"> {{ __('remove stored secret') }}</label>@endif</div>
                </div>
            </x-card>
        </div>
    </div>
    <div class="d-flex gap-2 mb-4">
        <button class="btn btn-primary">{{ __('Save') }}</button>
        <a class="btn btn-outline-secondary" href="{{ route('notifications.profiles.index') }}">{{ __('Cancel') }}</a>
    </div>
</form>
@endsection
