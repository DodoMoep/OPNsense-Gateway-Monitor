@extends('layouts.app')
@section('title', $user->exists ? __('Edit user') : __('New user'))
@section('content')
<form method="POST" action="{{ $user->exists ? route('users.update', $user) : route('users.store') }}" autocomplete="off">
    @csrf @if($user->exists) @method('PUT') @endif
    <div class="row g-3">
        <div class="col-lg-6">
            <x-card :title="__('Account')" icon="user">
                <div class="row">
                    <x-field name="name" :label="__('Name')" :value="$user->name" required />
                    <x-field name="email" :label="__('E-mail')" type="email" :value="$user->email" required />
                    <x-field name="password" :label="__('Password')" type="password" autocomplete="new-password" :help="$user->exists ? __('Leave empty to keep') : __('Empty = user receives a reset link by e-mail')" />
                    <x-field name="password_confirmation" :label="__('Confirm password')" type="password" autocomplete="new-password" />
                    <div class="col-md-6 mb-3"><label class="form-label">{{ __('Role') }}</label>
                        <select name="role" class="form-select" required>@foreach($roles as $r)<option value="{{ $r }}" @selected(old('role', $user->roles->first()?->name) === $r)>{{ __('role.'.$r) }}</option>@endforeach</select></div>
                    <div class="col-md-3 mb-3"><label class="form-label">{{ __('Language') }}</label>
                        <select name="locale" class="form-select"><option value="de" @selected(old('locale', $user->locale) === 'de')>Deutsch</option><option value="en" @selected(old('locale', $user->locale) === 'en')>English</option></select></div>
                    <x-field name="timezone" :label="__('Time zone')" :value="$user->timezone" col="col-md-3" />
                    <x-check name="is_active" :label="__('Active')" :checked="$user->is_active" />
                </div>
            </x-card>
        </div>
        <div class="col-lg-6">
            <x-card :title="__('Tenant assignment')" icon="building">
                <p class="small text-body-secondary">{{ __('Customers grant access to all their sites; individual sites restrict access to that site. Not required for super administrators.') }}</p>
                <select name="scopes[]" class="form-select" multiple size="14">
                    @foreach($customers as $c)
                        <option value="c:{{ $c->id }}" @selected(in_array('c:'.$c->id, old('scopes', $selectedScopes), true))>{{ __('Customer') }}: {{ $c->name }}</option>
                        @foreach($sites->where('customer_id', $c->id) as $s)
                            <option value="s:{{ $s->id }}" @selected(in_array('s:'.$s->id, old('scopes', $selectedScopes), true))>&nbsp;&nbsp;↳ {{ __('Site') }}: {{ $s->name }}</option>
                        @endforeach
                    @endforeach
                </select>
            </x-card>
        </div>
    </div>
    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk"></i> {{ __('Save') }}</button>
</form>
@endsection
