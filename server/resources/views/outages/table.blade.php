@php($compact = $compact ?? false)
@php($showGateway = $showGateway ?? true)
<div class="table-responsive">
<table class="table table-sm table-hover mb-0" @unless($compact) data-datatable data-order='[[0,"desc"]]' @endunless>
    <thead><tr><th>{{ __('Start') }}</th><th>{{ __('End') }}</th>@if($showGateway)<th>{{ __('Gateway') }}</th>@endif @unless($compact)<th>{{ __('Customer / Site / Firewall') }}</th>@endunless<th>{{ __('Kind') }}</th><th>{{ __('Duration') }}</th><th>{{ __('Cause') }}</th><th>{{ __('Source') }}</th><th>{{ __('Confidence') }}</th></tr></thead>
    <tbody>
    @foreach($outages as $o)
        <tr>
            <td data-order="{{ $o->started_at?->getTimestamp() ?? 0 }}">@if($o->started_at)<x-dt :value="$o->started_at" />@else<span class="text-body-secondary" title="{{ __('Start unknown – not invented') }}">{{ __('unknown') }}@if($o->start_lower_bound) ({{ __('after') }} <x-dt :value="$o->start_lower_bound" />)@endif</span>@endif</td>
            <td>@if($o->ended_at)<x-dt :value="$o->ended_at" />@else<span class="badge text-bg-danger">{{ __('ongoing') }}</span>@endif</td>
            @if($showGateway)<td>@if($o->gateway)<a href="{{ route('gateways.show', $o->gateway) }}">{{ $o->gateway->label() }}</a>@endif</td>@endif
            @unless($compact)<td>{{ $o->firewall?->site?->customer?->name }} / {{ $o->firewall?->site?->name }} / {{ $o->firewall?->name }}</td>@endunless
            <td><x-state :value="$o->kind" /></td>
            <td data-order="{{ $o->duration_seconds ?? -1 }}">{{ $o->duration_seconds !== null ? \App\Support\Format::duration($o->duration_seconds) : ($o->ended_at ? __('unknown') : \App\Support\Format::duration($o->started_at ? (int) $o->started_at->diffInSeconds(now(), true) : null)) }}</td>
            <td class="small">{{ $o->cause }}</td>
            <td>{{ __('source.'.$o->source) }}</td>
            <td><x-confidence :value="$o->confidence" /></td>
        </tr>
    @endforeach
    @if($compact && $outages->isEmpty())<tr><td colspan="9" class="text-body-secondary">{{ __('No outages') }}</td></tr>@endif
    </tbody>
</table>
</div>
