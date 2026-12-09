@php($showFirewall = $showFirewall ?? true)
<div class="table-responsive">
<table class="table table-sm table-hover mb-0" @if($showFirewall) data-datatable @endif>
    <thead><tr>
        @if($showFirewall)<th>{{ __('Firewall') }}</th>@endif
        <th>{{ __('Gateway') }}</th><th>{{ __('Status') }}</th><th class="text-end">{{ __('Prio') }}</th><th>{{ __('Gateway IP') }}</th><th>{{ __('Monitor IP') }}</th>
        <th class="text-end">RTT</th><th class="text-end">RTTd</th><th class="text-end">{{ __('Loss') }}</th><th>{{ __('Default') }}</th><th>{{ __('Measured') }}</th>
    </tr></thead>
    <tbody>
    @foreach($gateways as $gw)
        <tr class="{{ $gw->present_in_config ? '' : 'text-body-secondary' }}">
            @if($showFirewall)<td>{{ $gw->firewall->site->name }} / {{ $gw->firewall->name }}</td>@endif
            <td><a href="{{ route('gateways.show', $gw) }}">{{ $gw->label() }}</a>
                @if($gw->connection_type)<span class="badge text-bg-light border">{{ __('conn.'.$gw->connection_type) }}</span>@endif
                @unless($gw->present_in_config)<span class="badge text-bg-secondary">{{ __('not in configuration') }}</span>@endunless
                @if($gw->interface_description)<br><small class="text-body-secondary">{{ $gw->interface_description }} ({{ $gw->device }})</small>@endif</td>
            <td><x-state :value="$gw->state" /> @if($gw->raw_status)<small class="text-body-secondary" title="{{ __('Original status') }}">{{ $gw->raw_status }}</small>@endif</td>
            <td class="text-end">{{ $gw->priority ?? '–' }}</td>
            <td><code>{{ $gw->gateway_ip ?? '–' }}</code>@if($gw->is_dynamic) <small class="text-body-secondary">dyn</small>@endif</td>
            <td><code>{{ $gw->monitor_ip ?? '–' }}</code>@if($gw->monitoring_disabled) <span class="badge text-bg-secondary">{{ __('off') }}</span>@endif</td>
            <td class="text-end" data-order="{{ $gw->rtt_ms ?? -1 }}">{{ \App\Support\Format::num($gw->rtt_ms, 1, 'ms') }}</td>
            <td class="text-end" data-order="{{ $gw->rttd_ms ?? -1 }}">{{ \App\Support\Format::num($gw->rttd_ms, 1, 'ms') }}</td>
            <td class="text-end" data-order="{{ $gw->loss_pct ?? -1 }}">{{ \App\Support\Format::pct($gw->loss_pct, 1) }}</td>
            <td>@if($gw->is_default_route)<i class="fa-solid fa-route text-primary" data-bs-toggle="tooltip" title="{{ __('Current default route') }}"></i>@endif</td>
            <td><x-dt :value="$gw->last_measured_at" /></td>
        </tr>
    @endforeach
    </tbody>
</table>
</div>
