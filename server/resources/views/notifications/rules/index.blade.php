@extends('layouts.app')
@section('title', __('Notification rules'))
@section('content')
@include('notifications._nav')
<x-card :flush="true">
    <x-slot:actions>@if($canManage)<a class="btn btn-sm btn-primary" href="{{ route('notifications.rules.create') }}"><i class="fa-solid fa-plus"></i> {{ __('New rule') }}</a>@endif</x-slot:actions>
    <table class="table table-sm table-hover mb-0" data-datatable>
        <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Scope') }}</th><th>{{ __('Events') }}</th><th>{{ __('Recipients') }}</th><th>{{ __('Profile') }}</th><th>{{ __('Timing') }}</th><th></th></tr></thead>
        <tbody>
        @forelse($rules as $rule)
            <tr class="{{ $rule->is_enabled ? '' : 'text-body-secondary' }}">
                <td>{{ $rule->name }} @unless($rule->is_enabled)<span class="badge text-bg-secondary">{{ __('disabled') }}</span>@endunless
                    @if($rule->description)<div class="small text-body-secondary">{{ \Illuminate\Support\Str::limit($rule->description, 80) }}</div>@endif</td>
                <td class="small"><span class="badge text-bg-light">{{ __('scope.'.$rule->scopeLabel()) }}</span>
                    {{ $rule->customer?->name ?? __('global') }}@if($rule->site) / {{ $rule->site->name }}@endif @if($rule->firewall) / {{ $rule->firewall->name }}@endif
                    @if($rule->gateway) / {{ $rule->gateway->name }}@endif @if($rule->gatewayGroup) / {{ $rule->gatewayGroup->name }}@endif @if($rule->collector) / {{ $rule->collector->name }}@endif</td>
                <td class="small">{{ $rule->event_types ? implode(', ', array_map(fn ($t) => __('event.'.$t), $rule->event_types)) : __('all') }} · ≥ {{ __('severity.'.$rule->min_severity) }}</td>
                <td class="small">
                    @foreach($rule->assignments->where('step', 0) as $a)
                        <span class="badge text-bg-light">{{ strtoupper($a->field) }}: {{ $a->group ? '👥 '.$a->group->name : ($a->recipient->email ?? '?') }}</span>
                    @endforeach
                    @foreach($rule->webhooks as $w)<span class="badge text-bg-light">Webhook: {{ $w->name }}</span>@endforeach
                    @if($rule->escalationSteps())<span class="badge text-bg-warning">{{ trans_choice(':count escalation step|:count escalation steps', count($rule->escalationSteps())) }}</span>@endif
                </td>
                <td class="small">{{ $rule->transportProfile?->name ?? __('default') }}</td>
                <td class="small">
                    {{ __('min. :s s', ['s' => $rule->min_duration_seconds]) }}
                    @if($rule->correlation_enabled) · {{ __('correlation :s s', ['s' => $rule->correlationWindow()]) }}@endif
                    @if($rule->repeat_interval_seconds) · {{ __('repeat :m min', ['m' => intdiv($rule->repeat_interval_seconds, 60)]) }}@endif
                    @if($rule->time_windows) · <i class="fa-solid fa-clock" title="{{ __('Time windows') }}"></i>@endif
                </td>
                <td class="text-nowrap">@if($canManage)
                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('notifications.rules.edit', $rule) }}"><i class="fa-solid fa-pen"></i></a>
                    <x-delete-button :action="route('notifications.rules.destroy', $rule)" label="" />
                @endif</td>
            </tr>
        @empty
            <tr><td colspan="7" class="text-body-secondary">{{ __('No rules') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</x-card>
<x-card :title="__('Rule resolution')" icon="circle-info">
    <p class="small mb-0">{{ __('Rules are evaluated per incident from the most specific scope (gateway, gateway group, firewall/collector, site, customer) to global rules. An address that already receives a message through a more specific rule is removed from less specific rules; the delivery log shows this as "covered by a more specific rule".') }}</p>
</x-card>
@endsection
