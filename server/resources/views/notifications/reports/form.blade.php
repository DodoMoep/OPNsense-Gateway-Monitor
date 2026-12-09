@extends('layouts.app')
@section('title', $schedule->exists ? __('Edit report') : __('New report'))
@section('content')
@include('notifications._nav')
@php($sel = fn (string $field, $current) => old($field, $current))
<form method="POST" action="{{ $schedule->exists ? route('notifications.reports.update', $schedule) : route('notifications.reports.store') }}">
    @csrf @if($schedule->exists) @method('PUT') @endif
    <div class="row g-3">
        <div class="col-xl-6">
            <x-card :title="__('Report')" icon="file-lines">
                <div class="row">
                    <x-field name="name" :label="__('Name')" :value="$schedule->name" :required="true" />
                    <x-check name="is_enabled" :label="__('Enabled')" :checked="$schedule->is_enabled ?? true" />
                    <div class="col-md-4 mb-3"><label class="form-label">{{ __('Interval') }}</label>
                        <select name="interval" class="form-select">@foreach(\App\Models\ReportSchedule::INTERVALS as $i)<option value="{{ $i }}" @selected($sel('interval', $schedule->interval) === $i)>{{ __('interval.'.$i) }}</option>@endforeach</select></div>
                    <div class="col-md-3 mb-3"><label class="form-label">{{ __('Send time') }}</label><input type="time" name="send_time" class="form-control" value="{{ $sel('send_time', $schedule->send_time) }}" required></div>
                    <div class="col-md-5 mb-3"><label class="form-label">{{ __('Time zone') }}</label>
                        <select name="timezone" class="form-select">@foreach($timezones as $tz)<option value="{{ $tz }}" @selected($sel('timezone', $schedule->timezone) === $tz)>{{ $tz }}</option>@endforeach</select></div>
                    <div class="col-md-4 mb-3"><label class="form-label">{{ __('Language') }}</label>
                        <select name="locale" class="form-select">@foreach(['de' => 'Deutsch', 'en' => 'English'] as $code => $label)<option value="{{ $code }}" @selected($sel('locale', $schedule->locale) === $code)>{{ $label }}</option>@endforeach</select></div>
                    <div class="col-md-8 mb-3"><label class="form-label">{{ __('Formats') }}</label><div>
                        <label class="me-3"><input type="checkbox" checked disabled> {{ __('HTML in the e-mail') }}</label><input type="hidden" name="formats[]" value="html">
                        @foreach(['pdf' => __('PDF attachment'), 'csv' => __('CSV attachment')] as $f => $label)
                            <label class="me-3"><input type="checkbox" name="formats[]" value="{{ $f }}" @checked(in_array($f, old('formats', $schedule->formats ?? []), true))> {{ $label }}</label>
                        @endforeach</div></div>
                    <div class="col-12 form-text mb-2">{{ __('The report covers the previous complete period (e.g. the previous month) and is sent on the first day of the new period at the send time.') }}</div>
                </div>
            </x-card>
            <x-card :title="__('Scope')" icon="crosshairs">
                <div class="row g-2">
                    <div class="col-md-6"><label class="form-label">{{ __('Customer') }}</label>
                        <select name="customer_id" class="form-select" @if($schedule->exists && !$unrestricted) disabled @endif>
                            @if($unrestricted)<option value="">{{ __('all customers') }}</option>@endif
                            @foreach($customers as $c)<option value="{{ $c->id }}" @selected((string) $sel('customer_id', $schedule->customer_id) === (string) $c->id)>{{ $c->name }}</option>@endforeach
                        </select></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Site') }}</label>
                        <select name="site_id" class="form-select"><option value="">{{ __('all') }}</option>@foreach($sites as $s)<option value="{{ $s->id }}" @selected((string) $sel('site_id', $schedule->site_id) === (string) $s->id)>{{ $s->customer->name }} / {{ $s->name }}</option>@endforeach</select></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Firewall') }}</label>
                        <select name="firewall_id" class="form-select"><option value="">{{ __('all') }}</option>@foreach($firewalls as $f)<option value="{{ $f->id }}" @selected((string) $sel('firewall_id', $schedule->firewall_id) === (string) $f->id)>{{ $f->name }}</option>@endforeach</select></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Gateway') }}</label>
                        <select name="gateway_id" class="form-select"><option value="">{{ __('all') }}</option>@foreach($gateways as $g)<option value="{{ $g->id }}" @selected((string) $sel('gateway_id', $schedule->gateway_id) === (string) $g->id)>{{ $g->firewall?->name }} / {{ $g->name }}</option>@endforeach</select></div>
                    @foreach(['site_id', 'firewall_id', 'gateway_id'] as $f)@error($f)<div class="col-12 text-danger small">{{ $message }}</div>@enderror @endforeach
                </div>
            </x-card>
        </div>
        <div class="col-xl-6">
            <x-card :title="__('Recipients')" icon="address-book">
                @include('notifications._recipients-select', ['prefix' => 'recipients', 'selected' => old('recipients', $assignments)])
                <div class="row g-2 mt-2">
                    <div class="col-md-6"><label class="form-label">{{ __('Sending profile') }}</label>
                        <select name="transport_profile_id" class="form-select"><option value="">{{ __('Default profile (customer, then global)') }}</option>
                            @foreach($profiles as $p)<option value="{{ $p->id }}" @selected((string) $sel('transport_profile_id', $schedule->transport_profile_id) === (string) $p->id)>{{ $p->name }}</option>@endforeach
                        </select>@error('transport_profile_id')<div class="text-danger small">{{ $message }}</div>@enderror</div>
                    <div class="col-md-6"><label class="form-label">{{ __('Template set') }}</label>
                        <input name="template_set" class="form-control" list="template-sets" value="{{ $sel('template_set', $schedule->template_set) }}" placeholder="default">
                        <datalist id="template-sets">@foreach($templateSets as $t)<option value="{{ $t }}">@endforeach</datalist></div>
                </div>
            </x-card>
            <x-card :title="__('Key figures')" icon="table">
                @php($metrics = old('metrics', $schedule->metrics ?? \App\Models\ReportSchedule::METRICS))
                <div class="row">
                    @foreach(\App\Models\ReportSchedule::METRICS as $m)
                        <div class="col-md-6"><label><input type="checkbox" name="metrics[]" value="{{ $m }}" @checked(in_array($m, $metrics, true))> {{ __('metric.'.$m) }}</label></div>
                    @endforeach
                </div>
                <div class="form-text">{{ __('Unknown periods and maintenance are always reported separately.') }}</div>
            </x-card>
        </div>
    </div>
    <div class="d-flex gap-2 mb-4">
        <button class="btn btn-primary">{{ __('Save') }}</button>
        <a class="btn btn-outline-secondary" href="{{ route('notifications.reports.index') }}">{{ __('Cancel') }}</a>
    </div>
</form>
@endsection
