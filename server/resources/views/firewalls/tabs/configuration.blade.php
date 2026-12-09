<div class="row g-3">
    <div class="col-xl-7"><x-card :title="__('Configuration warnings')" icon="triangle-exclamation" :flush="true">@include('warnings.table', ['warnings' => $warnings, 'showFirewall' => false])</x-card></div>
    <div class="col-xl-5">
        <x-card :title="__('Configuration snapshots')" icon="camera" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Kind') }}</th><th>{{ __('Captured') }}</th><th>{{ __('Last confirmed') }}</th><th>{{ __('Hash') }}</th></tr></thead>
                <tbody>@foreach($snapshots as $s)<tr><td>{{ __('capability.'.$s->kind) }}</td><td><x-dt :value="$s->captured_at" /></td><td><x-dt :value="$s->last_seen_at" /></td><td><code>{{ substr($s->hash, 0, 10) }}</code></td></tr>@endforeach</tbody>
            </table>
        </x-card>
        <p class="small text-body-secondary">{{ __('The monitor only reads the configuration. Corrections must be made on the firewall.') }}</p>
    </div>
</div>
