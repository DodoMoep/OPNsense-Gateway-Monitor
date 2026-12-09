@extends('layouts.app')
@section('title', $collector->exists ? __('Edit collector') : __('New collector'))
@section('content')
<form method="POST" action="{{ $collector->exists ? route('collectors.update', $collector) : route('collectors.store') }}">
    @csrf @if($collector->exists) @method('PUT') @endif
    <x-card>
        <div class="row">
            <div class="col-md-6 mb-3">
                <label class="form-label">{{ __('Site') }} <span class="text-danger">*</span></label>
                <select name="site_id" class="form-select" required>@foreach($sites as $site)<option value="{{ $site->id }}" @selected((int) old('site_id', $collector->site_id) === $site->id)>{{ $site->customer->name }} / {{ $site->name }}</option>@endforeach</select>
            </div>
            <x-field name="name" :label="__('Name')" :value="$collector->name" required />
            <x-field name="description" :label="__('Description')" type="textarea" :value="$collector->description" col="col-12" />
            <x-field name="buffer_days" :label="__('Buffer target (days)')" type="number" min="1" :value="$collector->buffer_days" required col="col-md-4" />
            <x-field name="buffer_max_mb" :label="__('Max. buffer size (MiB)')" type="number" min="64" :value="$collector->buffer_max_mb" required col="col-md-4" />
            <x-field name="heartbeat_interval" :label="__('Heartbeat interval (s)')" type="number" min="10" :value="$collector->heartbeat_interval" required col="col-md-4" />
            <x-field name="batch_size" :label="__('Batch size (records)')" type="number" min="10" :value="$collector->batch_size" required col="col-md-4" />
            <x-field name="sync_parallelism" :label="__('Sync parallelism')" type="number" min="1" max="4" :value="$collector->sync_parallelism" required col="col-md-4" />
        </div>
        <button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk"></i> {{ __('Save') }}</button>
    </x-card>
</form>
@endsection
