<div class="mb-3">
    @foreach(['1h', '24h', '7d', '30d'] as $r)<a href="{{ route('firewalls.show', [$firewall, 'tab' => 'measurements', 'range' => $r]) }}" class="btn btn-sm {{ request('range', '24h') === $r ? 'btn-primary' : 'btn-outline-primary' }}">{{ __('range.'.$r) }}</a> @endforeach
</div>
<div class="row g-3">
    @foreach($firewall->gateways->where('present_in_config', true) as $gw)
        <div class="col-xl-6">
            <x-card :title="$gw->label()" icon="chart-line">
                <x-slot:actions><x-state :value="$gw->state" /></x-slot:actions>
                <div class="chart-container"><canvas data-src="{{ route('gateways.chart', [$gw, 'range' => request('range', '24h')]) }}"></canvas></div>
            </x-card>
        </div>
    @endforeach
</div>
