<div class="row g-3">
    <div class="col-xl-6">
        <x-card :title="__('Synchronization state')" icon="rotate" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Stream') }}</th><th>{{ __('Source') }}</th><th>{{ __('Watermark (local)') }}</th><th>{{ __('Last success') }}</th><th>{{ __('Errors') }}</th></tr></thead>
                <tbody>
                @foreach($syncStates as $s)
                    <tr><td><code>{{ $s->stream }}</code></td><td>{{ $s->source }}</td><td>{{ $s->watermark_local ?? '–' }}</td><td><x-dt :value="$s->last_success_at" /></td>
                        <td>@if($s->consecutive_failures)<span class="badge text-bg-danger" title="{{ $s->last_error }}">{{ $s->consecutive_failures }}</span>@else 0 @endif</td></tr>
                @endforeach
                </tbody>
            </table>
        </x-card>
        @can('sync.trigger')
        <x-card :title="__('Manual historical import')" icon="download">
            <form method="POST" action="{{ route('firewalls.import', $firewall) }}" class="row g-2 align-items-end">
                @csrf
                <div class="col-sm-7"><label class="form-label">{{ __('Import logs from') }}</label><input type="datetime-local" name="from" class="form-control"></div>
                <div class="col-sm-5"><button class="btn btn-primary w-100" type="submit">{{ __('Start import') }}</button></div>
            </form>
            @if($firewall->collector_reimport)<div class="alert alert-info mt-2 mb-0 small">{{ __('Re-import requested from collector since :from', ['from' => $firewall->collector_reimport['from_local'] ?? '?']) }}</div>@endif
            <hr>
            <form method="POST" action="{{ route('firewalls.rebuild', $firewall) }}" class="row g-2 align-items-end" data-confirm="{{ __('Recompute outages and failover episodes from this point?') }}">
                @csrf
                <div class="col-sm-7"><label class="form-label">{{ __('Rebuild derived data from') }}</label><input type="datetime-local" name="from" class="form-control" required></div>
                <div class="col-sm-5"><button class="btn btn-outline-primary w-100" type="submit">{{ __('Rebuild') }}</button></div>
            </form>
        </x-card>
        @endcan
    </div>
    <div class="col-xl-6">
        <x-card :title="__('Import runs')" icon="list-check" :flush="true">
            <table class="table table-sm mb-0" data-datatable data-order='[[0,"desc"]]' data-page-length="10">
                <thead><tr><th>{{ __('Started') }}</th><th>{{ __('Stream') }}</th><th>{{ __('Mode') }}</th><th>{{ __('Status') }}</th><th class="text-end">{{ __('Pages') }}</th><th class="text-end">{{ __('New') }}</th><th class="text-end">{{ __('Duplicates') }}</th></tr></thead>
                <tbody>@foreach($importRuns as $r)<tr><td><x-dt :value="$r->started_at" /></td><td><code>{{ $r->stream }}</code></td><td>{{ $r->mode }}</td><td><x-state :value="$r->status" :label="$r->status" />@if($r->gap_detected) <span class="badge text-bg-warning">{{ __('gap') }}</span>@endif @if($r->anomalies)<i class="fa-solid fa-circle-info" data-bs-toggle="tooltip" title="{{ implode(', ', $r->anomalies) }}"></i>@endif</td><td class="text-end">{{ $r->pages }}</td><td class="text-end">{{ $r->rows_new }}</td><td class="text-end">{{ $r->rows_duplicate }}</td></tr>@endforeach</tbody>
            </table>
        </x-card>
        <x-card :title="__('Data gaps')" icon="chart-gantt" :flush="true">@include('partials.gaps', ['gaps' => $gaps])</x-card>
    </div>
</div>
