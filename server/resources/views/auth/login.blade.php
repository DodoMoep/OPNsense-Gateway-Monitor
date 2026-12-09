@extends('layouts.guest')
@section('title', __('Log in'))
@section('content')
<form method="POST" action="{{ route('login') }}">
    @csrf
    <div class="mb-3">
        <label class="form-label" for="email">{{ __('E-mail') }}</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" class="form-control @error('email') is-invalid @enderror" required autofocus autocomplete="username">
        @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="mb-3">
        <label class="form-label" for="password">{{ __('Password') }}</label>
        <input id="password" type="password" name="password" class="form-control" required autocomplete="current-password">
    </div>
    <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" name="remember" id="remember" value="1">
        <label class="form-check-label" for="remember">{{ __('Remember me') }}</label>
    </div>
    <button class="btn btn-primary w-100" type="submit"><i class="fa-solid fa-right-to-bracket me-1"></i>{{ __('Log in') }}</button>
    <div class="text-center mt-3"><a href="{{ route('password.request') }}">{{ __('Forgot your password?') }}</a></div>
</form>
@endsection
