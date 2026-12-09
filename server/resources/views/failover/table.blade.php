@php($compact = $compact ?? false)
<div class="table-responsive">
<table class="table table-sm table-hover mb-0" @unless($compact) data-datatable data-order='[[0,"desc"]]' @endunless>
    <thead><tr><th>{{ __('Start') }}</th>@unless($compact)<th>{{ __('Customer / Site / Firewall') }}</th>@endunless<th>{{ __('Family') }}</th><th>{{ __('Original gateway') }}</th><th>{{ __('Replacement path') }}</th><th>{{ __('Duration') }}</th><th>{{ __('Cause') }}</th><th>{{ __('Status') }}</th><th>{{ __('Confidence') }}</th></tr></thead>
    <tbody>
    @foreach($episodes as $ep)
        <tr>
            <td><a href="{{ route('failover.show', $ep) }}"><x-dt :value="$ep->started_at" /></a></td>
            @unless($compact)<td>{{ $ep->firewall->site->customer->name ?? '' }} / {{ $ep->firewall->site->name }} / {{ $ep->firewall->name }}</td>@endunless
            <td>{{ $ep->address_family }}</td>
            <td>{{ $ep->originGateway?->name ?? $ep->origin_ip ?? '?' }}</td>
            <td><div class="ogm-path">@foreach($ep->path ?? [] as $step)<span class="badge text-bg-warning" title="{{ \App\Support\Format::duration($step['seconds']) }}">{{ $step['name'] ?? $step['ip'] }}</span><i class="fa-solid fa-arrow-right small"></i>@endforeach<span class="badge text-bg-{{ $ep->status === 'closed' ? 'success' : 'secondary' }}">{{ $ep->status === 'closed' ? ($ep->originGateway?->name ?? $ep->origin_ip) : '…' }}</span></div></td>
            <td data-order="{{ $ep->duration_seconds ?? ($ep->started_at ? now()->getTimestamp() - $ep->started_at->getTimestamp() : 0) }}">{{ $ep->duration_seconds !== null ? \App\Support\Format::duration($ep->duration_seconds) : __('ongoing') }}</td>
            <td class="small">{{ $ep->cause }}</td>
            <td><x-state :value="$ep->status" :label="__('episode.'.$ep->status)" /></td>
            <td><x-confidence :value="$ep->confidence" /></td>
        </tr>
    @endforeach
    @if($compact && $episodes->isEmpty())<tr><td colspan="8" class="text-body-secondary">{{ __('No failover episodes') }}</td></tr>@endif
    </tbody>
</table>
</div>
