<div class="table-responsive">
<table class="table table-sm table-hover mb-0" data-datatable>
    <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Customer / Site') }}</th><th>{{ __('Mode') }}</th><th>{{ __('Reachability') }}</th><th>{{ __('Last data') }}</th><th class="text-end">{{ __('Gateways') }}</th></tr></thead>
    <tbody>
    @foreach($firewalls as $fw)
        <tr>
            <td><a href="{{ route('firewalls.show', $fw) }}">{{ $fw->name }}</a> @unless($fw->is_enabled)<span class="badge text-bg-secondary">{{ __('disabled') }}</span>@endunless @if($fw->maintenance_mode)<span class="badge text-bg-info">{{ __('Maintenance') }}</span>@endif</td>
            <td>{{ $fw->customer?->name }} / {{ $fw->site?->name }}</td>
            <td>{{ __('mode.'.$fw->monitoring_mode) }}@if($fw->collector) <small>({{ $fw->collector->name }})</small>@endif</td>
            <td><x-state :value="$fw->reachability" /></td>
            <td><x-dt :value="$fw->last_data_at" /></td>
            <td class="text-end">{{ $fw->gateways_count ?? $fw->gateways->count() }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
</div>
