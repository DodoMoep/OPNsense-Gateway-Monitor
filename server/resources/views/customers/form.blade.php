@extends('layouts.app')
@section('title', $customer->exists ? __('Edit customer') : __('New customer'))
@section('content')
<form method="POST" action="{{ $customer->exists ? route('customers.update', $customer) : route('customers.store') }}">
    @csrf @if($customer->exists) @method('PUT') @endif
    <x-card>
        <div class="row">
            <x-field name="name" :label="__('Name')" :value="$customer->name" required />
            <x-field name="customer_number" :label="__('Customer number')" :value="$customer->customer_number" required />
            <x-field name="description" :label="__('Description')" type="textarea" :value="$customer->description" col="col-12" />
            <x-field name="contact_name" :label="__('Contact person')" :value="$customer->contact_name" />
            <x-field name="contact_email" :label="__('Contact e-mail')" type="email" :value="$customer->contact_email" />
            <x-field name="contact_phone" :label="__('Contact phone')" :value="$customer->contact_phone" />
            <x-field name="timezone" :label="__('Time zone')" :value="$customer->timezone" required :help="__('IANA name, e.g. Europe/Berlin')" />
            <div class="col-md-6 mb-3">
                <label class="form-label">{{ __('Status') }}</label>
                <select name="status" class="form-select">
                    @foreach(['active', 'inactive'] as $s)<option value="{{ $s }}" @selected(old('status', $customer->status) === $s)>{{ __('state.'.$s) }}</option>@endforeach
                </select>
            </div>
            <x-check name="notifications_enabled" :label="__('Notifications enabled')" :checked="$customer->notifications_enabled" />
        </div>
        <button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk"></i> {{ __('Save') }}</button>
    </x-card>
</form>
@endsection
