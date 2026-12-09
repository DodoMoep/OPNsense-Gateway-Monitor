<div class="row g-3">
    <div class="col-xl-5">
        <x-card :title="__('Capability matrix')" icon="table-cells" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Function') }}</th><th>{{ __('Endpoint') }}</th><th>{{ __('Status') }}</th><th>{{ __('Checked') }}</th></tr></thead>
                <tbody>
                @foreach($endpoints as $endpoint)
                    @php($cap = $firewall->capabilities->firstWhere('capability', $endpoint->value))
                    <tr>
                        <td>{{ __('capability.'.$endpoint->value) }}</td>
                        <td><code class="small">{{ $endpoint->method() }} {{ $endpoint->path() }}</code></td>
                        <td>@if($cap)<x-state :value="$cap->status === 'supported' ? 'supported' : 'failed'" :label="__('capstatus.'.$cap->status)" />@if($cap->http_status) <small>HTTP {{ $cap->http_status }}</small>@endif @if($cap->message)<i class="fa-solid fa-circle-info" data-bs-toggle="tooltip" title="{{ $cap->message }}"></i>@endif @else <x-state value="unknown" />@endif</td>
                        <td><x-dt :value="$cap?->checked_at" /></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </x-card>
        <p class="small text-body-secondary">{{ __('Tested reference version: OPNsense :v. Other versions are shown as untested until verified.', ['v' => config('ogm.reference_opnsense_version')]) }}</p>
    </div>
    <div class="col-xl-7">
        <x-card :title="__('Recent API calls')" icon="list" :flush="true">
            <table class="table table-sm mb-0" data-datatable data-order='[[0,"desc"]]' data-page-length="25">
                <thead><tr><th>{{ __('Time') }}</th><th>{{ __('Function') }}</th><th>{{ __('Source') }}</th><th>{{ __('Status') }}</th><th class="text-end">ms</th></tr></thead>
                <tbody>@foreach($runs as $run)<tr><td><x-dt :value="$run->observed_at" /></td><td>{{ __('capability.'.$run->kind) }}</td><td>{{ $run->source }}</td><td><x-state :value="$run->status === 'success' ? 'ok' : 'failed'" :label="$run->status === 'success' ? 'OK' : $run->error_class" />@if($run->http_status) <small>{{ $run->http_status }}</small>@endif</td><td class="text-end">{{ $run->duration_ms }}</td></tr>@endforeach</tbody>
            </table>
        </x-card>
    </div>
</div>
