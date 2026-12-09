@php($compact = $compact ?? false)
<div class="table-responsive">
<table class="table table-sm table-hover mb-0" @unless($compact) data-datatable data-order='[[0,"desc"]]' @endunless>
    <thead><tr>
        <th>{{ __('Time') }}</th><th>{{ __('Type') }}</th><th>{{ __('Severity') }}</th>
        @unless($compact)<th>{{ __('Customer / Site') }}</th>@endunless
        <th>{{ __('Object') }}</th><th>{{ __('Summary') }}</th><th>{{ __('Confidence') }}</th>
    </tr></thead>
    <tbody>
    @foreach($events as $event)
        <tr>
            <td><x-dt :value="$event->occurred_at" /> @if($event->is_historical)<i class="fa-solid fa-clock-rotate-left text-body-secondary" data-bs-toggle="tooltip" title="{{ __('Received late (historical)') }}"></i>@endif</td>
            <td><a href="{{ route('events.show', $event) }}">{{ __('event.'.$event->type) }}</a></td>
            <td><x-state :value="$event->severity" :label="__('severity.'.$event->severity)" /></td>
            @unless($compact)<td>{{ $event->customer?->name }} / {{ $event->site?->name }}</td>@endunless
            <td>{{ $event->firewall?->name ?? $event->collector?->name }}@if($event->gateway) / {{ $event->gateway->name }}@endif</td>
            <td class="small">{{ \Illuminate\Support\Str::limit($event->summary, 120) }}</td>
            <td><x-confidence :value="$event->confidence" /></td>
        </tr>
    @endforeach
    @if($compact && $events->isEmpty())<tr><td colspan="6" class="text-body-secondary">{{ __('No events') }}</td></tr>@endif
    </tbody>
</table>
</div>
