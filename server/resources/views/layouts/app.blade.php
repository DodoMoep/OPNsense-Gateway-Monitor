<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" data-theme="{{ auth()->user()?->theme ?? 'auto' }}" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @hasSection('refresh')<meta name="ogm-refresh" content="@yield('refresh')">@endif
    <title>@yield('title') · {{ config('app.name') }}</title>
    @vite(['resources/scss/app.scss', 'resources/js/app.js'])
</head>
<body>
@php
    $user = auth()->user();
    $nav = [
        ['dashboard', 'gauge-high', __('Dashboard'), 'monitoring.view'],
        ['customers.index', 'building', __('Customers'), 'monitoring.view'],
        ['sites.index', 'location-dot', __('Sites'), 'monitoring.view'],
        ['firewalls.index', 'shield-halved', __('Firewalls'), 'monitoring.view'],
        ['gateways.index', 'network-wired', __('Gateways'), 'monitoring.view'],
        ['groups.index', 'layer-group', __('Groups'), 'monitoring.view'],
        ['failover.index', 'shuffle', __('Failover'), 'monitoring.view'],
        ['outages.index', 'plug-circle-xmark', __('Outages'), 'monitoring.view'],
        ['events.index', 'list', __('Events'), 'monitoring.view'],
        ['statistics.index', 'chart-line', __('Statistics'), 'monitoring.view'],
        ['collectors.index', 'satellite-dish', __('Collectors'), 'monitoring.view'],
        ['warnings.index', 'triangle-exclamation', __('Configuration warnings'), 'monitoring.view'],
        ['notifications.index', 'bell', __('Notifications'), 'notifications.view'],
        ['maintenance.index', 'screwdriver-wrench', __('Maintenance windows'), 'monitoring.view'],
        ['users.index', 'users', __('Users'), 'users.manage'],
        ['settings.index', 'gear', __('Settings'), 'settings.manage'],
        ['system.status', 'server', __('System status'), 'system.view'],
        ['audit.index', 'clipboard-list', __('Audit log'), 'audit.view'],
    ];
@endphp
@php($chartI18n = ['rtt' => __('RTT (ms)'), 'rttd' => __('RTT deviation (ms)'), 'loss' => __('Packet loss (%)')])
<script type="application/json" id="ogm-i18n">@json($chartI18n)</script>
<div class="ogm-layout">
    <nav class="ogm-sidebar p-3 d-flex flex-column">
        <a href="{{ route('dashboard') }}" class="d-flex align-items-center mb-3 text-decoration-none text-reset">
            <i class="fa-solid fa-tower-broadcast fa-lg text-primary me-2"></i>
            <span class="fw-bold">Gateway Monitor</span>
        </a>
        <ul class="nav nav-pills flex-column gap-1 mb-auto">
            @foreach($nav as [$route, $icon, $label, $permission])
                @can($permission)
                    <li class="nav-item">
                        <a href="{{ route($route) }}" class="nav-link {{ request()->routeIs(str_replace('.index', '', $route).'*') ? 'active' : '' }}">
                            <i class="fa-solid fa-{{ $icon }}"></i>{{ $label }}
                        </a>
                    </li>
                @endcan
            @endforeach
        </ul>
        <div class="small text-body-secondary mt-3">v{{ config('app.version') }}</div>
    </nav>
    <div class="ogm-main d-flex flex-column">
        <header class="navbar border-bottom px-3 py-2 gap-2">
            <button class="btn btn-outline-secondary d-lg-none" type="button" data-sidebar-toggle aria-label="{{ __('Menu') }}"><i class="fa-solid fa-bars"></i></button>
            <h1 class="h5 mb-0 me-auto">@yield('title')</h1>
            <form method="POST" action="{{ route('locale') }}" class="d-flex">
                @csrf
                <select name="locale" class="form-select form-select-sm" aria-label="{{ __('Language') }}" data-autosubmit>
                    <option value="de" @selected(app()->getLocale() === 'de')>Deutsch</option>
                    <option value="en" @selected(app()->getLocale() === 'en')>English</option>
                </select>
                <noscript><button class="btn btn-sm btn-secondary ms-1">OK</button></noscript>
            </form>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-theme-toggle title="{{ __('Light/dark mode') }}"><i class="fa-solid fa-circle-half-stroke"></i></button>
            <div class="dropdown">
                <button class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" type="button"><i class="fa-solid fa-user"></i> {{ $user?->name }}</button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><a class="dropdown-item" href="{{ route('profile.edit') }}"><i class="fa-solid fa-id-card me-1"></i>{{ __('Profile') }}</a></li>
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <form method="POST" action="{{ route('logout') }}">@csrf
                            <button class="dropdown-item" type="submit"><i class="fa-solid fa-right-from-bracket me-1"></i>{{ __('Log out') }}</button>
                        </form>
                    </li>
                </ul>
            </div>
        </header>
        <main class="p-3 flex-grow-1">
            @if(session('status'))
                <div class="alert alert-success alert-dismissible fade show">{{ session('status') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            @endif
            @if($errors->any())
                <div class="alert alert-danger">
                    <ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                </div>
            @endif
            @yield('content')
        </main>
        <footer class="border-top px-3 py-2 small text-body-secondary">
            {{ __('Times shown in :tz', ['tz' => \App\Support\Format::tz()]) }} · {{ __('Unknown periods are never counted as available.') }}
        </footer>
    </div>
</div>
</body>
</html>
