<div class="row g-3">
    <div class="col-xl-6">
        <x-card :title="__('Current routing table')" icon="route" :flush="true">
            <x-slot:actions><small class="text-body-secondary">{{ __('As of') }} <x-dt :value="$firewall->latest_routes_at" /></small></x-slot:actions>
            <div class="table-responsive" style="max-height: 32rem;">
            <table class="table table-sm mb-0" data-datatable data-page-length="50">
                <thead><tr><th>{{ __('Protocol') }}</th><th>{{ __('Destination') }}</th><th>{{ __('Gateway') }}</th><th>{{ __('Flags') }}</th><th>{{ __('Interface') }}</th></tr></thead>
                <tbody>
                @foreach($firewall->latest_routes ?? [] as $route)
                    <tr class="{{ ($route['destination'] ?? '') === 'default' ? 'table-primary' : '' }}">
                        <td>{{ $route['proto'] ?? '' }}</td><td><code>{{ $route['destination'] ?? '' }}</code></td><td><code>{{ $route['gateway'] ?? '' }}</code></td>
                        <td>{{ $route['flags'] ?? '' }}</td><td>{{ $route['netif'] ?? '' }} {{ $route['intf_description'] ?? '' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
        </x-card>
    </div>
    <div class="col-xl-6">
        <x-card :title="__('Default route history')" icon="clock-rotate-left" :flush="true">
            <table class="table table-sm mb-0" data-datatable data-order='[[0,"desc"]]'>
                <thead><tr><th>{{ __('Valid from') }}</th><th>{{ __('Family') }}</th><th>{{ __('Default routes') }}</th><th>{{ __('Last seen') }}</th></tr></thead>
                <tbody>
                @foreach($snapshots as $s)
                    <tr><td><x-dt :value="$s->valid_from" /></td><td>{{ $s->address_family }}</td>
                        <td>@forelse($s->default_routes ?? [] as $r)<code>{{ $r['gateway'] }}</code> <small>{{ $r['interface'] ?: $r['netif'] }}</small><br>@empty<span class="text-body-secondary">{{ __('none') }}</span>@endforelse
                            @if(count($s->default_routes ?? []) > 1)<span class="badge text-bg-info">{{ __('multiple default routes – preference unknown') }}</span>@endif</td>
                        <td><x-dt :value="$s->last_seen_at" /></td></tr>
                @endforeach
                </tbody>
            </table>
        </x-card>
        <x-card :title="__('Default route changes')" icon="shuffle" :flush="true">
            @include('failover.changes', ['changes' => $routeChanges])
        </x-card>
    </div>
</div>
