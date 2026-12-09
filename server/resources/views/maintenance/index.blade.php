@extends('layouts.app')
@section('title', __('Maintenance windows'))
@section('content')
<div class="row g-3">
    <div class="col-xl-8">
        <x-card :flush="true">
            <table class="table table-sm table-hover mb-0" data-datatable data-order='[[0,"desc"]]'>
                <thead><tr><th>{{ __('Start') }}</th><th>{{ __('End') }}</th><th>{{ __('Title') }}</th><th>{{ __('Scope') }}</th><th>{{ __('Suppress notifications') }}</th><th>{{ __('SLA exclusion') }}</th><th></th></tr></thead>
                <tbody>
                @foreach($windows as $w)
                    <tr class="{{ $w->starts_at->isPast() && $w->ends_at->isFuture() ? 'table-info' : '' }}">
                        <td><x-dt :value="$w->starts_at" /></td><td><x-dt :value="$w->ends_at" /></td><td>{{ $w->title }}</td>
                        <td class="small">{{ $w->customer->name }}@if($w->site) / {{ $w->site->name }}@endif @if($w->firewall) / {{ $w->firewall->name }}@endif @if($w->gateway) / {{ $w->gateway->name }}@endif</td>
                        <td>{{ $w->suppress_notifications ? __('yes') : __('no') }}</td><td>{{ $w->exclude_from_sla ? __('yes') : __('no') }}</td>
                        <td>@if($canManage)<x-delete-button :action="route('maintenance.destroy', $w)" label="" />@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </x-card>
    </div>
    @if($canManage)
    <div class="col-xl-4">
        <x-card :title="__('New maintenance window')" icon="plus">
            <form method="POST" action="{{ route('maintenance.store') }}" class="row g-2">
                @csrf
                <div class="col-12"><label class="form-label">{{ __('Title') }}</label><input name="title" class="form-control" required></div>
                <div class="col-12"><label class="form-label">{{ __('Customer') }}</label><select name="customer_id" class="form-select" required>@foreach($customers as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select></div>
                <div class="col-12"><label class="form-label">{{ __('Site') }}</label><select name="site_id" class="form-select"><option value="">{{ __('all') }}</option>@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->customer->name }} / {{ $s->name }}</option>@endforeach</select></div>
                <div class="col-12"><label class="form-label">{{ __('Firewall') }}</label><select name="firewall_id" class="form-select"><option value="">{{ __('all') }}</option>@foreach($firewalls as $f)<option value="{{ $f->id }}">{{ $f->name }}</option>@endforeach</select></div>
                <div class="col-12"><label class="form-label">{{ __('Gateway') }}</label><select name="gateway_id" class="form-select"><option value="">{{ __('all') }}</option>@foreach($gateways as $g)<option value="{{ $g->id }}">{{ $g->firewall?->name }} / {{ $g->name }}</option>@endforeach</select></div>
                <div class="col-6"><label class="form-label">{{ __('Start') }}</label><input type="datetime-local" name="starts_at" class="form-control" required></div>
                <div class="col-6"><label class="form-label">{{ __('End') }}</label><input type="datetime-local" name="ends_at" class="form-control" required></div>
                <div class="col-12"><label class="form-label">{{ __('Description') }}</label><textarea name="description" class="form-control" rows="2"></textarea></div>
                <x-check name="suppress_notifications" :label="__('Suppress notifications')" :checked="true" col="col-12" />
                <x-check name="exclude_from_sla" :label="__('Exclude from SLA availability')" :checked="true" col="col-12" />
                <div class="col-12"><button class="btn btn-primary">{{ __('Save') }}</button></div>
            </form>
        </x-card>
    </div>
    @endif
</div>
@endsection
