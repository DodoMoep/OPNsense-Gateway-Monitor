@extends('layouts.app')
@section('title', __('Profile'))
@section('content')
<div class="row g-3">
    <div class="col-xl-6">
        <x-card :title="__('Personal settings')" icon="id-card">
            <form method="POST" action="{{ route('profile.update') }}" class="row">
                @csrf @method('PUT')
                <x-field name="name" :label="__('Name')" :value="$user->name" required />
                <div class="col-md-6 mb-3"><label class="form-label">{{ __('Language') }}</label><select name="locale" class="form-select"><option value="de" @selected($user->locale === 'de')>Deutsch</option><option value="en" @selected($user->locale === 'en')>English</option></select></div>
                <x-field name="timezone" :label="__('Display time zone')" :value="$user->timezone" :help="__('Empty = :tz', ['tz' => config('app.display_timezone')])" />
                <div class="col-md-6 mb-3"><label class="form-label">{{ __('Theme') }}</label><select name="theme" class="form-select">@foreach(['auto', 'light', 'dark'] as $t)<option value="{{ $t }}" @selected($user->theme === $t)>{{ __('theme.'.$t) }}</option>@endforeach</select></div>
                <div class="col-12"><button class="btn btn-primary">{{ __('Save') }}</button></div>
            </form>
        </x-card>
        <x-card :title="__('Change password')" icon="lock">
            <form method="POST" action="{{ route('profile.password') }}" class="row">
                @csrf @method('PUT')
                <x-field name="current_password" :label="__('Current password')" type="password" required autocomplete="current-password" col="col-12" />
                <x-field name="password" :label="__('New password')" type="password" required autocomplete="new-password" />
                <x-field name="password_confirmation" :label="__('Confirm password')" type="password" required autocomplete="new-password" />
                <div class="col-12"><button class="btn btn-primary">{{ __('Change password') }}</button></div>
            </form>
        </x-card>
    </div>
    <div class="col-xl-6">
        <x-card :title="__('Two-factor authentication')" icon="shield">
            @if($recoveryCodes)
                <div class="alert alert-warning"><strong>{{ __('Recovery codes (shown only once)') }}:</strong><pre class="mb-0 mt-2">{{ implode("\n", $recoveryCodes) }}</pre></div>
            @endif
            @if($user->hasTwoFactorEnabled())
                <p><i class="fa-solid fa-check text-success"></i> {{ __('Two-factor authentication is enabled.') }}</p>
                <form method="POST" action="{{ route('profile.2fa.disable') }}" class="row g-2">
                    @csrf @method('DELETE')
                    <div class="col-sm-8"><input type="password" name="current_password" class="form-control" placeholder="{{ __('Current password') }}" required></div>
                    <div class="col-sm-4"><button class="btn btn-outline-danger w-100">{{ __('Disable') }}</button></div>
                </form>
            @elseif($pendingSecret)
                <p>{{ __('Add this key to your authenticator app (TOTP, SHA1, 6 digits, 30 s) and confirm with a code:') }}</p>
                <code class="d-block fs-5 mb-2 user-select-all">{{ trim(chunk_split($pendingSecret, 4, ' ')) }}</code>
                <p class="small text-break"><code>{{ \App\Security\Totp::uri($pendingSecret, $user->email, config('app.name')) }}</code></p>
                <form method="POST" action="{{ route('profile.2fa.confirm') }}" class="row g-2">
                    @csrf
                    <div class="col-sm-8"><input name="code" class="form-control" inputmode="numeric" autocomplete="one-time-code" placeholder="123456" required></div>
                    <div class="col-sm-4"><button class="btn btn-primary w-100">{{ __('Confirm') }}</button></div>
                </form>
            @else
                <p>{{ __('Protect your account with a second factor.') }}</p>
                <form method="POST" action="{{ route('profile.2fa.enable') }}">@csrf<button class="btn btn-primary">{{ __('Enable two-factor authentication') }}</button></form>
            @endif
        </x-card>
        @can('api.tokens')
        <x-card :title="__('API tokens')" icon="key">
            @if($newToken)
                <div class="alert alert-warning"><strong>{{ __('New token (shown only once)') }}:</strong> <code id="new-token" class="user-select-all">{{ $newToken }}</code> <button type="button" class="btn btn-sm btn-outline-dark" data-copy="#new-token"><i class="fa-solid fa-copy"></i></button></div>
            @endif
            <table class="table table-sm">
                <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Abilities') }}</th><th>{{ __('Last used') }}</th><th>{{ __('Expires') }}</th><th></th></tr></thead>
                <tbody>@forelse($tokens as $t)<tr><td>{{ $t->name }}</td><td class="small">{{ implode(', ', $t->abilities ?? []) }}</td><td><x-dt :value="$t->last_used_at" /></td><td><x-dt :value="$t->expires_at" /></td><td><x-delete-button :action="route('profile.tokens.destroy', $t->id)" label="" /></td></tr>@empty<tr><td colspan="5" class="text-body-secondary">{{ __('No tokens') }}</td></tr>@endforelse</tbody>
            </table>
            <form method="POST" action="{{ route('profile.tokens.store') }}" class="row g-2">
                @csrf
                <div class="col-md-4"><input name="name" class="form-control" placeholder="{{ __('Name, e.g. zabbix') }}" required></div>
                <div class="col-md-4"><select name="abilities[]" class="form-select" multiple size="3" required>@foreach($abilities as $a)<option value="{{ $a }}" @selected($a === 'read')>{{ $a }}</option>@endforeach</select></div>
                <div class="col-md-2"><input type="number" name="expires_days" class="form-control" placeholder="{{ __('days') }}" min="1"></div>
                <div class="col-md-2"><button class="btn btn-primary w-100">{{ __('Create') }}</button></div>
            </form>
            <p class="small text-body-secondary mt-2 mb-0">{{ __('Tokens act with your permissions and tenant scope. Use them for the REST API (Authorization: Bearer).') }}</p>
        </x-card>
        @endcan
    </div>
</div>
@endsection
