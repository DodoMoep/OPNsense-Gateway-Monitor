<div class="row g-3">
    <div class="col-lg-5">
        <x-card :title="__('Firewall')" icon="shield-halved">
            <dl class="row mb-0 small">
                <dt class="col-5">{{ __('Customer') }}</dt><dd class="col-7"><a href="{{ route('customers.show', $firewall->customer) }}">{{ $firewall->customer->name }}</a></dd>
                <dt class="col-5">{{ __('Site') }}</dt><dd class="col-7"><a href="{{ route('sites.show', $firewall->site) }}">{{ $firewall->site->name }}</a></dd>
                <dt class="col-5">{{ __('Hostname') }}</dt><dd class="col-7">{{ $firewall->hostname ?: '–' }}</dd>
                <dt class="col-5">{{ __('API base URL') }}</dt><dd class="col-7"><code>{{ $firewall->base_url }}</code></dd>
                <dt class="col-5">{{ __('OPNsense version') }}</dt><dd class="col-7">{{ $firewall->opnsense_version ?: __('not reliably determinable with read-only privileges') }}</dd>
                <dt class="col-5">{{ __('Time zone') }}</dt><dd class="col-7">{{ $firewall->effectiveTimezone() }}</dd>
                <dt class="col-5">{{ __('Last successful contact') }}</dt><dd class="col-7"><x-dt :value="$firewall->last_success_at" /></dd>
                <dt class="col-5">{{ __('Last attempt') }}</dt><dd class="col-7"><x-dt :value="$firewall->last_attempt_at" /></dd>
                <dt class="col-5">{{ __('Last data') }}</dt><dd class="col-7"><x-dt :value="$firewall->last_data_at" /></dd>
                <dt class="col-5">{{ __('Last synchronization') }}</dt><dd class="col-7"><x-dt :value="$firewall->last_sync_at" /></dd>
                @if($firewall->last_error)<dt class="col-5">{{ __('Last error') }}</dt><dd class="col-7"><span class="badge text-bg-danger">{{ $firewall->last_error_class }}</span> {{ $firewall->last_error }}</dd>@endif
            </dl>
        </x-card>
        <x-card :title="__('Recent events')" icon="list" :flush="true">@include('events.table', ['events' => $recentEvents, 'compact' => true])</x-card>
    </div>
    <div class="col-lg-7">
        <x-card :title="__('Gateways')" icon="network-wired" :flush="true">@include('gateways.table', ['gateways' => $firewall->gateways, 'showFirewall' => false])</x-card>
        <div class="row g-3">
            <div class="col-md-4"><x-kpi :label="__('Active outages')" :value="$openOutages->count()" icon="plug-circle-xmark" :variant="$openOutages->isEmpty() ? 'success' : 'danger'" /></div>
            <div class="col-md-4"><x-kpi :label="__('Active failovers')" :value="$openEpisodes->count()" icon="shuffle" :variant="$openEpisodes->isEmpty() ? 'success' : 'warning'" /></div>
            <div class="col-md-4"><x-kpi :label="__('Configuration warnings')" :value="$warningsCount" icon="triangle-exclamation" :variant="$warningsCount ? 'warning' : 'success'" /></div>
        </div>
    </div>
</div>
