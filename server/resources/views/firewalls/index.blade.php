@extends('layouts.app')
@section('title', __('Firewalls'))
@section('content')
<x-card :flush="true">
    <x-slot:actions>@can('firewalls.manage')<a href="{{ route('firewalls.create') }}" class="btn btn-sm btn-primary"><i class="fa-solid fa-plus"></i> {{ __('New firewall') }}</a>@endcan</x-slot:actions>
    @include('firewalls.table', ['firewalls' => $firewalls])
</x-card>
@endsection
