@php($compact = $compact ?? false)
@php($showFirewall = $showFirewall ?? ! $compact)
<div class="table-responsive">
<table class="table table-sm table-hover mb-0" @unless($compact) data-datatable data-order='[[1,"desc"]]' @endunless>
    <thead><tr><th>{{ __('Severity') }}</th><th>{{ __('Detected') }}</th>@if($showFirewall)<th>{{ __('Firewall') }}</th>@endif<th>{{ __('Warning') }}</th><th>{{ __('Status') }}</th>@unless($compact)<th></th>@endunless</tr></thead>
    <tbody>
    @foreach($warnings as $w)
        <tr>
            <td><x-state :value="$w->severity" :label="__('severity.'.$w->severity)" /></td>
            <td><x-dt :value="$w->first_detected_at" /></td>
            @if($showFirewall)<td>{{ $w->firewall?->site?->name }} / {{ $w->firewall?->name }}</td>@endif
            <td>{{ __('warning.'.$w->code, collect($w->context ?? [])->map(fn ($v) => is_array($v) ? implode(', ', $v) : (string) $v)->all()) }}
                @if(! empty($w->context['suggestions']))<br><small class="text-body-secondary">{{ __('Did you mean') }}: {{ implode(', ', $w->context['suggestions']) }}?</small>@endif</td>
            <td>@if($w->resolved_at)<span class="badge text-bg-success">{{ __('resolved') }}</span>@elseif($w->acknowledged_at)<span class="badge text-bg-secondary">{{ __('acknowledged') }}</span>@else<span class="badge text-bg-warning">{{ __('open') }}</span>@endif</td>
            @unless($compact)<td>@if(! $w->resolved_at && ! $w->acknowledged_at)@can('warnings.acknowledge')<form method="POST" action="{{ route('warnings.acknowledge', $w) }}">@csrf<button class="btn btn-sm btn-outline-secondary">{{ __('Acknowledge') }}</button></form>@endcan @endif</td>@endunless
        </tr>
    @endforeach
    @if($compact && $warnings->isEmpty())<tr><td colspan="5" class="text-success">{{ __('No warnings') }}</td></tr>@endif
    </tbody>
</table>
</div>
