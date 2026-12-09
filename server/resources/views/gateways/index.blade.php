@extends('layouts.app')
@section('title', __('Gateways'))
@section('refresh', '60')
@section('content')
<x-card :flush="true">@include('gateways.table', ['gateways' => $gateways, 'showFirewall' => true])</x-card>
@endsection
