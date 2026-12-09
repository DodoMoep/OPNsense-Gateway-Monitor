@extends('layouts.guest')
@section('title', __('Forgot password'))
@section('content')
<form method="POST" action="{{ route('password.email') }}">
    @csrf
    <p class="text-body-secondary">{{ __('We will send a password reset link if the address belongs to an account.') }}</p>
    <div class="mb-3">
        <label class="form-label" for="email">{{ __('E-mail') }}</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" class="form-control @error('email') is-invalid @enderror" required autofocus>
        @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <button class="btn btn-primary w-100" type="submit">{{ __('Send reset link') }}</button>
    <div class="text-center mt-3"><a href="{{ route('login') }}">{{ __('Back to login') }}</a></div>
</form>
@endsection
