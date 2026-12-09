@extends('layouts.app')
@section('title', __('Configuration warnings'))
@section('content')
<div class="mb-3"><a href="{{ route('warnings.index', ['resolved' => request()->boolean('resolved') ? 0 : 1]) }}" class="btn btn-sm btn-outline-secondary">{{ request()->boolean('resolved') ? __('Only open warnings') : __('Include resolved') }}</a></div>
<x-card :flush="true">@include('warnings.table', ['warnings' => $warnings])</x-card>
<p class="small text-body-secondary">{{ __('Warnings are only reported. The monitor never changes the firewall configuration.') }}</p>
@endsection
