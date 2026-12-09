<div class="table-responsive">
<table class="table table-sm mb-0" data-datatable data-order='[[0,"desc"]]' data-page-length="10">
    <thead><tr><th>{{ __('Time') }}</th>@isset($showFirewall)<th>{{ __('Firewall') }}</th>@endisset<th>{{ __('Family') }}</th><th>{{ __('From') }}</th><th>{{ __('To') }}</th><th>{{ __('Classification') }}</th><th>{{ __('Source') }}</th><th>{{ __('Confidence') }}</th></tr></thead>
    <tbody>
    @foreach($changes as $c)
        <tr><td><x-dt :value="$c->changed_at" /></td>@isset($showFirewall)<td>{{ $c->firewall->site->name }} / {{ $c->firewall->name }}</td>@endisset<td>{{ $c->address_family }}</td>
            <td>{{ $c->fromGateway?->name }} <code>{{ $c->from_ip ?? '?' }}</code></td><td>{{ $c->toGateway?->name }} <code>{{ $c->to_ip }}</code></td>
            <td><span class="badge text-bg-light border">{{ __('class.'.$c->classification) }}</span>@if($c->down_gateways)<br><small class="text-body-secondary">{{ __('down') }}: {{ implode(', ', $c->down_gateways) }}</small>@endif</td>
            <td>{{ __('source.'.$c->source) }}</td><td><x-confidence :value="$c->confidence" /></td></tr>
    @endforeach
    </tbody>
</table>
</div>
