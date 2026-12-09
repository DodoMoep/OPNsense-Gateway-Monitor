<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" data-theme="auto" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · {{ config('app.name') }}</title>
    @vite(['resources/scss/app.scss', 'resources/js/app.js'])
</head>
<body class="bg-body-tertiary d-flex align-items-center min-vh-100">
<main class="container" style="max-width: 26rem;">
    <div class="text-center mb-4">
        <i class="fa-solid fa-tower-broadcast fa-3x text-primary"></i>
        <h1 class="h4 mt-2">{{ config('app.name') }}</h1>
    </div>
    <div class="card shadow-sm">
        <div class="card-body p-4">
            @if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif
            @yield('content')
        </div>
    </div>
    <form method="POST" action="{{ route('locale') }}" class="text-center mt-3">
        @csrf
        <button name="locale" value="de" class="btn btn-link btn-sm">Deutsch</button>
        <button name="locale" value="en" class="btn btn-link btn-sm">English</button>
    </form>
</main>
</body>
</html>
