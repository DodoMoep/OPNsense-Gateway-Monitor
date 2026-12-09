@extends('layouts.app')
@section('title', $site->customer->name.' / '.$site->name)
@section('refresh', '120')
@section('content')
<div class="d-flex gap-2 mb-3">
    @can('sites.manage')<a href="{{ route('sites.edit', $site) }}" class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-pen"></i> {{ __('Edit') }}</a>
    <x-delete-button :action="route('sites.destroy', $site)" :confirm="__('Delete site with all firewalls and history?')" />@endcan
    @can('firewalls.manage')<a href="{{ route('firewalls.create', ['site' => $site->id]) }}" class="btn btn-sm btn-primary"><i class="fa-solid fa-plus"></i> {{ __('New firewall') }}</a>@endcan
</div>
<div class="row g-3">
    <div class="col-xl-7">
        @foreach($site->firewalls as $fw)
            <x-card :title="$fw->name" icon="shield-halved" :flush="true">
                <x-slot:actions><x-state :value="$fw->reachability" /> <span class="badge text-bg-light border">{{ __('mode.'.$fw->monitoring_mode) }}</span> <a href="{{ route('firewalls.show', $fw) }}" class="btn btn-sm btn-outline-primary">{{ __('Details') }}</a></x-slot:actions>
                @include('gateways.table', ['gateways' => $fw->gateways, 'showFirewall' => false])
            </x-card>
        @endforeach
        <x-card :title="__('Gateway groups')" icon="layer-group">
            <div class="row g-2">@foreach($groups as $group)<div class="col-md-6">@include('groups.card', ['group' => $group])</div>@endforeach</div>
            @if($groups->isEmpty())<span class="text-body-secondary">{{ __('No groups') }}</span>@endif
        </x-card>
    </div>
    <div class="col-xl-5">
        <x-card :title="__('Site')" icon="location-dot">
            <dl class="row mb-0 small">
                <dt class="col-5">{{ __('Code') }}</dt><dd class="col-7">{{ $site->code }}</dd>
                <dt class="col-5">{{ __('Time zone') }}</dt><dd class="col-7">{{ $site->effectiveTimezone() }}</dd>
                <dt class="col-5">{{ __('Address') }}</dt><dd class="col-7">{{ $site->address ?: '–' }}</dd>
                <dt class="col-5">{{ __('Collectors') }}</dt><dd class="col-7">@foreach($site->collectors as $c)<a href="{{ route('collectors.show', $c) }}">{{ $c->name }}</a> <x-state :value="$c->status === 'active' ? $c->connectivity : $c->status" /><br>@endforeach</dd>
            </dl>
        </x-card>
        <x-card :title="__('Configuration warnings')" icon="triangle-exclamation" :flush="true">@include('warnings.table', ['warnings' => $warnings, 'compact' => true])</x-card>
        <x-card :title="__('Failover episodes')" icon="shuffle" :flush="true">@include('failover.table', ['episodes' => $episodes, 'compact' => true])</x-card>
        <x-card :title="__('Outages')" icon="plug-circle-xmark" :flush="true">@include('outages.table', ['outages' => $outages, 'compact' => true])</x-card>
    </div>
</div>
@endsection
