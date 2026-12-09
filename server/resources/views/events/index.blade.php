@extends('layouts.app')
@section('title', __('Events'))
@section('content')
<form method="GET" class="row g-2 mb-3">
    <div class="col-sm-4 col-lg-3">
        <select name="type" class="form-select form-select-sm" data-autosubmit>
            <option value="">{{ __('All types') }}</option>
            @foreach($types as $type)<option value="{{ $type }}" @selected(request('type') === $type)>{{ __('event.'.$type) }}</option>@endforeach
        </select>
    </div>
    <div class="col-sm-4 col-lg-2">
        <select name="severity" class="form-select form-select-sm" data-autosubmit>
            <option value="">{{ __('All severities') }}</option>
            @foreach(['info', 'warning', 'critical'] as $s)<option value="{{ $s }}" @selected(request('severity') === $s)>{{ __('severity.'.$s) }}</option>@endforeach
        </select>
    </div>
</form>
<x-card :flush="true">@include('events.table', ['events' => $events])</x-card>
@endsection
