@extends('layouts.app')
@section('title', __('Gateway groups'))
@section('content')
<div class="row g-3">@foreach($groups as $group)<div class="col-lg-6 col-xxl-4">@include('groups.card', ['group' => $group])</div>@endforeach</div>
@if($groups->isEmpty())<p class="text-body-secondary">{{ __('No groups') }}</p>@endif
<p class="small text-body-secondary mt-3">{{ __('The active tier is derived from gateway states and the group trigger. It is not reported by OPNsense and does not prove where traffic flows.') }}</p>
@endsection
