@extends('layouts.app')
@section('title', __('Incident'))
@section('content')
@include('notifications._nav')
<div class="row g-3">
    <div class="col-xl-4">
        <x-card :title="$incident->title" icon="bolt">
            <dl class="row small mb-0">
                <dt class="col-5">{{ __('Status') }}</dt><dd class="col-7"><x-state :value="$incident->status" /></dd>
                <dt class="col-5">{{ __('Type') }}</dt><dd class="col-7">{{ __('incident_kind.'.$incident->kind) }}</dd>
                <dt class="col-5">{{ __('Severity') }}</dt><dd class="col-7">{{ __('severity.'.$incident->severity) }}</dd>
                <dt class="col-5">{{ __('Customer') }}</dt><dd class="col-7">{{ $incident->customer?->name ?? __('System') }}</dd>
                @if($incident->site)<dt class="col-5">{{ __('Site') }}</dt><dd class="col-7">{{ $incident->site->name }}</dd>@endif
                @if($incident->firewall)<dt class="col-5">{{ __('Firewall') }}</dt><dd class="col-7"><a href="{{ route('firewalls.show', $incident->firewall) }}">{{ $incident->firewall->name }}</a></dd>@endif
                @if($incident->collector)<dt class="col-5">{{ __('Collector') }}</dt><dd class="col-7">{{ $incident->collector->name }}</dd>@endif
                <dt class="col-5">{{ __('Start') }}</dt><dd class="col-7"><x-dt :value="$incident->opened_at" /></dd>
                <dt class="col-5">{{ __('End') }}</dt><dd class="col-7"><x-dt :value="$incident->resolved_at" /></dd>
                @if($incident->resolved_at)<dt class="col-5">{{ __('Duration') }}</dt><dd class="col-7">{{ \App\Support\Format::duration((int) $incident->opened_at->diffInSeconds($incident->resolved_at, true)) }}</dd>@endif
                @if($incident->failoverEpisode)<dt class="col-5">{{ __('Failover episode') }}</dt><dd class="col-7"><a href="{{ route('failover.index') }}">#{{ $incident->failoverEpisode->id }}</a></dd>@endif
                <dt class="col-5">{{ __('Correlation key') }}</dt><dd class="col-7"><code>{{ $incident->correlation_key }}</code></dd>
                @if($incident->is_historical)<dt class="col-5">{{ __('Historical') }}</dt><dd class="col-7">{{ __('yes') }}</dd>@endif
            </dl>
            @if($incident->kind === 'offline_review' && !empty($incident->details))
                <hr><div class="small">
                    {{ __('Offline period') }}: {{ \App\Support\Format::dt(\Carbon\CarbonImmutable::parse($incident->details['offline_from'] ?? $incident->opened_at)) }} – {{ \App\Support\Format::dt(\Carbon\CarbonImmutable::parse($incident->details['offline_to'] ?? $incident->resolved_at)) }}<br>
                    {{ __('Measurements') }}: {{ $incident->details['measurements_count'] ?? 0 }} · {{ __('Outages') }}: {{ $incident->details['outages_count'] ?? 0 }} · {{ __('Failover') }}: {{ $incident->details['failovers_count'] ?? 0 }}
                    @if(!empty($incident->details['incomplete']))<div class="text-danger mt-1">{{ __('Synchronization was incomplete when the review was created.') }}</div>@endif
                </div>
            @endif
        </x-card>
    </div>
    <div class="col-xl-8">
        <x-card :title="__('Events')" icon="list" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Time') }}</th><th>{{ __('Type') }}</th><th>{{ __('Summary') }}</th><th>{{ __('Confidence') }}</th></tr></thead>
                <tbody>
                @foreach($events as $e)
                    <tr>
                        <td class="text-nowrap"><x-dt :value="$e->occurred_at" /></td>
                        <td>{{ __('event.'.$e->type) }} @if($e->is_historical)<span class="badge text-bg-secondary">{{ __('historical') }}</span>@endif</td>
                        <td class="small"><a href="{{ route('events.show', $e) }}">{{ $e->summary }}</a></td>
                        <td><x-confidence :value="$e->confidence" /></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </x-card>
        <x-card :title="__('Messages')" icon="paper-plane" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>#</th><th>{{ __('Message') }}</th><th>{{ __('Rule') }}</th><th>{{ __('Profile') }}</th><th>{{ __('Recipients') }}</th><th>{{ __('Status') }}</th></tr></thead>
                <tbody>
                @forelse($deliveries as $d)
                    <tr>
                        <td>@if($canViewLog)<a href="{{ route('notifications.deliveries.show', $d) }}">{{ $d->id }}</a>@else{{ $d->id }}@endif</td>
                        <td>{{ __('kind.'.$d->kind) }}</td>
                        <td class="small">{{ $d->rule?->name ?? '–' }}</td>
                        <td class="small">{{ $d->profile?->name ?? '–' }}</td>
                        <td class="small text-break">{{ implode(', ', $d->allAddresses()) }}</td>
                        <td><x-state :value="$d->status" :label="__('delivery.'.$d->status)" />@if($d->suppression_reason)<div class="small text-body-secondary">{{ __('reason.'.$d->suppression_reason) }}</div>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="small text-body-secondary">{{ __('No messages for this incident (no matching rule).') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-card>
    </div>
</div>
@endsection
