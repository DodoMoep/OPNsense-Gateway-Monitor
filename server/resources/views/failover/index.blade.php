@extends('layouts.app')
@section('title', __('Failover'))
@section('content')
<div class="btn-group mb-3">
    <a href="{{ route('failover.index') }}" class="btn btn-sm {{ request('status') ? 'btn-outline-primary' : 'btn-primary' }}">{{ __('All') }}</a>
    <a href="{{ route('failover.index', ['status' => 'open']) }}" class="btn btn-sm {{ request('status') === 'open' ? 'btn-primary' : 'btn-outline-primary' }}">{{ __('Active') }}</a>
    <a href="{{ route('failover.index', ['status' => 'closed']) }}" class="btn btn-sm {{ request('status') === 'closed' ? 'btn-primary' : 'btn-outline-primary' }}">{{ __('Completed') }}</a>
</div>
<x-card :title="__('Failover episodes')" icon="shuffle" :flush="true">@include('failover.table', ['episodes' => $episodes])</x-card>
<x-card :title="__('Default route changes outside of episodes')" icon="route" :flush="true">@include('failover.changes', ['changes' => $changes, 'showFirewall' => true])</x-card>
<div class="alert alert-light border small">
    <strong>{{ __('Interpretation') }}:</strong>
    {{ __('A gateway outage is a monitoring alarm of one gateway. A default route change means OPNsense set another default route. A failover is a route change with evidence that the previous gateway failed. A derived group failover is computed from gateway states and group tiers. None of these proves where traffic actually flowed.') }}
</div>
@endsection
