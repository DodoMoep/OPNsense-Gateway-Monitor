@extends('layouts.app')
@section('title', __('event.'.$event->type))
@section('content')
<div class="row g-3">
    <div class="col-lg-6">
        <x-card :title="__('Event')" icon="circle-info">
            <dl class="row mb-0">
                <dt class="col-sm-4">{{ __('Occurred') }}</dt><dd class="col-sm-8"><x-dt :value="$event->occurred_at" /></dd>
                <dt class="col-sm-4">{{ __('Received') }}</dt><dd class="col-sm-8"><x-dt :value="$event->received_at" /> @if($event->is_historical)<span class="badge text-bg-secondary">{{ __('historical') }}</span>@endif</dd>
                <dt class="col-sm-4">{{ __('Severity') }}</dt><dd class="col-sm-8"><x-state :value="$event->severity" :label="__('severity.'.$event->severity)" /></dd>
                <dt class="col-sm-4">{{ __('Confidence') }}</dt><dd class="col-sm-8"><x-confidence :value="$event->confidence" /></dd>
                <dt class="col-sm-4">{{ __('Customer / Site') }}</dt><dd class="col-sm-8">{{ $event->customer?->name }} / {{ $event->site?->name }}</dd>
                @if($event->firewall)<dt class="col-sm-4">{{ __('Firewall') }}</dt><dd class="col-sm-8"><a href="{{ route('firewalls.show', $event->firewall) }}">{{ $event->firewall->name }}</a></dd>@endif
                @if($event->gateway)<dt class="col-sm-4">{{ __('Gateway') }}</dt><dd class="col-sm-8"><a href="{{ route('gateways.show', $event->gateway) }}">{{ $event->gateway->name }}</a></dd>@endif
                @if($event->collector)<dt class="col-sm-4">{{ __('Collector') }}</dt><dd class="col-sm-8"><a href="{{ route('collectors.show', $event->collector) }}">{{ $event->collector->name }}</a></dd>@endif
                <dt class="col-sm-4">{{ __('Summary') }}</dt><dd class="col-sm-8">{{ $event->summary }}</dd>
            </dl>
        </x-card>
        @if($event->rawLog)
            <x-card :title="__('Original log line')" icon="file-lines">
                <div class="small text-body-secondary mb-1">{{ $event->rawLog->local_timestamp }} ({{ __('firewall local time') }}) · {{ $event->rawLog->process_name }}[{{ $event->rawLog->pid }}]</div>
                <pre class="ogm-code mb-0">{{ $event->rawLog->line }}</pre>
            </x-card>
        @endif
    </div>
    <div class="col-lg-6">
        <x-card :title="__('Details')" icon="code"><pre class="ogm-code mb-0">{{ json_encode($event->details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre></x-card>
        <x-card :title="__('Notifications')" icon="bell" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Channel') }}</th><th>{{ __('Kind') }}</th><th>{{ __('Status') }}</th><th>{{ __('Sent') }}</th></tr></thead>
                <tbody>
                @forelse($deliveries as $d)
                    <tr><td>{{ $d->channel?->name }}</td><td>{{ $d->kind }}</td><td><x-state :value="$d->status" :label="$d->status.($d->suppression_reason ? ' ('.$d->suppression_reason.')' : '')" /></td><td><x-dt :value="$d->sent_at" /></td></tr>
                @empty
                    <tr><td colspan="4" class="text-body-secondary">{{ __('No notifications') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-card>
    </div>
</div>
@endsection
