@extends('layouts.app')
@section('title', __('Outages'))
@section('content')
<div class="btn-group mb-3">
    <a href="{{ route('outages.index') }}" class="btn btn-sm {{ request('status') ? 'btn-outline-primary' : 'btn-primary' }}">{{ __('All') }}</a>
    <a href="{{ route('outages.index', ['status' => 'open']) }}" class="btn btn-sm {{ request('status') === 'open' ? 'btn-primary' : 'btn-outline-primary' }}">{{ __('Active') }}</a>
    <a href="{{ route('outages.index', ['kind' => 'down']) }}" class="btn btn-sm {{ request('kind') === 'down' ? 'btn-primary' : 'btn-outline-primary' }}">{{ __('state.down') }}</a>
</div>
<x-card :flush="true">@include('outages.table', ['outages' => $outages])</x-card>
<p class="small text-body-secondary">{{ __('Firewall unreachability is never counted as a gateway outage. Outages with unknown start were already active when monitoring data began.') }}</p>
@endsection
