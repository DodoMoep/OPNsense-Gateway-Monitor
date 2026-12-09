@extends('layouts.app')
@section('title', $site->exists ? __('Edit site') : __('New site'))
@section('content')
<form method="POST" action="{{ $site->exists ? route('sites.update', $site) : route('sites.store') }}">
    @csrf @if($site->exists) @method('PUT') @endif
    <x-card>
        <div class="row">
            <div class="col-md-6 mb-3">
                <label class="form-label">{{ __('Customer') }} <span class="text-danger">*</span></label>
                <select name="customer_id" class="form-select" required>
                    @foreach($customers as $customer)<option value="{{ $customer->id }}" @selected((int) old('customer_id', $site->customer_id) === $customer->id)>{{ $customer->name }}</option>@endforeach
                </select>
            </div>
            <x-field name="name" :label="__('Name')" :value="$site->name" required />
            <x-field name="code" :label="__('Code')" :value="$site->code" required :help="__('Short code, letters, digits, - and _')" />
            <x-field name="timezone" :label="__('Time zone')" :value="$site->timezone" :help="__('Empty = customer time zone')" />
            <x-field name="address" :label="__('Address')" :value="$site->address" col="col-12" />
            <x-field name="description" :label="__('Description')" type="textarea" :value="$site->description" col="col-12" />
            <div class="col-md-6 mb-3">
                <label class="form-label">{{ __('Status') }}</label>
                <select name="status" class="form-select">@foreach(['active', 'inactive'] as $s)<option value="{{ $s }}" @selected(old('status', $site->status) === $s)>{{ __('state.'.$s) }}</option>@endforeach</select>
            </div>
        </div>
        <button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk"></i> {{ __('Save') }}</button>
    </x-card>
</form>
@endsection
