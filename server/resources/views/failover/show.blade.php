@extends('layouts.app')
@section('title', __('Failover episode').' – '.$episode->firewall->name)
@section('content')
@php($fmt = \App\Support\Format::class)
<div class="row g-3">
    <div class="col-xl-4">
        <x-card :title="__('Episode')" icon="shuffle">
            <dl class="row mb-0 small">
                <dt class="col-5">{{ __('Customer / Site') }}</dt><dd class="col-7">{{ $episode->firewall->site->customer->name }} / {{ $episode->firewall->site->name }}</dd>
                <dt class="col-5">{{ __('Firewall') }}</dt><dd class="col-7"><a href="{{ route('firewalls.show', [$episode->firewall, 'tab' => 'failover']) }}">{{ $episode->firewall->name }}</a></dd>
                <dt class="col-5">{{ __('Family') }}</dt><dd class="col-7">{{ $episode->address_family }}</dd>
                <dt class="col-5">{{ __('Original gateway') }}</dt><dd class="col-7">{{ $episode->originGateway?->name }} <code>{{ $episode->origin_ip }}</code></dd>
                <dt class="col-5">{{ __('Start') }}</dt><dd class="col-7"><x-dt :value="$episode->started_at" /></dd>
                <dt class="col-5">{{ __('End (failback)') }}</dt><dd class="col-7"><x-dt :value="$episode->ended_at" /></dd>
                <dt class="col-5">{{ __('Duration') }}</dt><dd class="col-7">{{ $episode->duration_seconds !== null ? $fmt::duration($episode->duration_seconds) : __('ongoing') }}</dd>
                <dt class="col-5">{{ __('Cause') }}</dt><dd class="col-7">{{ $episode->cause }}</dd>
                <dt class="col-5">{{ __('Status') }}</dt><dd class="col-7"><x-state :value="$episode->status" :label="__('episode.'.$episode->status)" /></dd>
                <dt class="col-5">{{ __('Confidence') }}</dt><dd class="col-7"><x-confidence :value="$episode->confidence" /></dd>
            </dl>
        </x-card>
        <x-card :title="__('Time per replacement gateway')" icon="stopwatch" :flush="true">
            <table class="table table-sm mb-0"><tbody>
            @foreach(collect($episode->path ?? [])->groupBy(fn ($s) => $s['name'] ?? $s['ip']) as $name => $steps)
                <tr><td>{{ $name }}</td><td class="text-end">{{ $steps->contains(fn ($s) => $s['seconds'] === null) ? __('ongoing') : $fmt::duration($steps->sum('seconds')) }}</td></tr>
            @endforeach
            </tbody></table>
        </x-card>
    </div>
    <div class="col-xl-8">
        <x-card :title="__('Timeline')" icon="bars-progress">
            @php($start = $episode->started_at->getTimestamp())
            @php($end = ($episode->ended_at ?? now())->getTimestamp())
            @php($span = max(1, $end - $start))
            <div class="ogm-timeline mb-2" style="height:2rem">
                @foreach($episode->path ?? [] as $i => $step)
                    @php($s = \Carbon\CarbonImmutable::parse($step['from'])->getTimestamp())
                    @php($e = $step['to'] ? \Carbon\CarbonImmutable::parse($step['to'])->getTimestamp() : $end)
                    <span class="{{ ['bg-warning', 'bg-info', 'bg-danger', 'bg-secondary'][$i % 4] }} text-dark small px-1 overflow-hidden" style="width: {{ 100 * ($e - $s) / $span }}%" title="{{ $step['name'] ?? $step['ip'] }}">{{ $step['name'] ?? $step['ip'] }}</span>
                @endforeach
            </div>
        </x-card>
        <x-card :title="__('Steps')" icon="list-ol" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>#</th><th>{{ __('Type') }}</th><th>{{ __('Time') }}</th><th>{{ __('From') }}</th><th>{{ __('To') }}</th><th>{{ __('Duration') }}</th><th>{{ __('Cause') }}</th><th>{{ __('Evidence') }}</th><th>{{ __('Confidence') }}</th></tr></thead>
                <tbody>
                @foreach($episode->events->sortBy('sequence') as $ev)
                    <tr><td>{{ $ev->sequence }}</td><td><span class="badge text-bg-{{ $ev->type === 'failback' ? 'success' : 'warning' }}">{{ __('class.'.$ev->type) }}</span></td><td><x-dt :value="$ev->started_at" /></td>
                        <td>{{ $ev->fromGateway?->name }} <code>{{ $ev->from_ip }}</code></td><td>{{ $ev->toGateway?->name }} <code>{{ $ev->to_ip }}</code></td>
                        <td>{{ $ev->type === 'failback' ? '–' : ($ev->duration_seconds !== null ? $fmt::duration($ev->duration_seconds) : __('ongoing')) }}</td>
                        <td class="small">{{ $ev->cause }}</td>
                        <td class="small">@if($ev->routeChange?->rawLog)<code title="{{ $ev->routeChange->rawLog->local_timestamp }}">{{ \Illuminate\Support\Str::limit(trim($ev->routeChange->rawLog->line), 80) }}</code>@else{{ __('source.'.($ev->routeChange?->source ?? 'routing_table')) }}@endif</td>
                        <td><x-confidence :value="$ev->confidence" /></td></tr>
                @endforeach
                </tbody>
            </table>
        </x-card>
        <x-card :title="__('Related outages')" icon="plug-circle-xmark" :flush="true">@include('outages.table', ['outages' => $outages, 'compact' => true])</x-card>
        <p class="small text-body-secondary">{{ __('A route change does not prove successful traffic over the new gateway.') }}</p>
    </div>
</div>
@endsection
