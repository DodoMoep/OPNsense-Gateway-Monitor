@extends('layouts.guest')
@section('title', __('Two-factor authentication'))
@section('content')
<p class="text-body-secondary">{{ __('Enter the 6-digit code from your authenticator app or one of your recovery codes.') }}</p>
<form method="POST" action="{{ route('two-factor.challenge') }}">
    @csrf
    <div class="mb-3">
        <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" class="form-control form-control-lg text-center @error('code') is-invalid @enderror" required autofocus>
        @error('code')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <button class="btn btn-primary w-100" type="submit">{{ __('Verify') }}</button>
</form>
<form method="POST" action="{{ route('logout') }}" class="text-center mt-3">@csrf<button class="btn btn-link btn-sm">{{ __('Log out') }}</button></form>
@endsection
