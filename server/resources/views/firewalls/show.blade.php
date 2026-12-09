@extends('layouts.app')
@section('title', $firewall->site->name.' / '.$firewall->name)
@section('content')
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <x-state :value="$firewall->reachability" />
    <span class="badge text-bg-light border">{{ __('mode.'.$firewall->monitoring_mode) }}@if($firewall->collector): {{ $firewall->collector->name }}@endif</span>
    @unless($firewall->verify_tls)<span class="badge text-bg-warning"><i class="fa-solid fa-lock-open"></i> {{ __('TLS not verified') }}</span>@endunless
    @if($firewall->maintenance_mode)<span class="badge text-bg-info">{{ __('Maintenance') }}</span>@endif
    <span class="ms-auto"></span>
    @can('sync.trigger')
        <form method="POST" action="{{ route('firewalls.test', $firewall) }}">@csrf<button class="btn btn-sm btn-outline-primary"><i class="fa-solid fa-stethoscope"></i> {{ __('Connection test') }}</button></form>
    @endcan
    @can('firewalls.manage')
        <a href="{{ route('firewalls.edit', $firewall) }}" class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-pen"></i> {{ __('Edit') }}</a>
        <x-delete-button :action="route('firewalls.destroy', $firewall)" :confirm="__('Delete firewall with complete history?')" />
    @endcan
</div>

<ul class="nav nav-tabs mb-3">
    @foreach($tabs as $t)
        <li class="nav-item"><a class="nav-link {{ $tab === $t ? 'active' : '' }}" href="{{ route('firewalls.show', [$firewall, 'tab' => $t]) }}">{{ __('tab.'.$t) }}</a></li>
    @endforeach
</ul>

@include('firewalls.tabs.'.$tab)
@endsection
