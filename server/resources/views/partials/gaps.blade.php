<table class="table table-sm mb-0">
    <thead><tr><th>{{ __('Data type') }}</th><th>{{ __('From') }}</th><th>{{ __('To') }}</th><th>{{ __('Duration') }}</th><th>{{ __('Reason') }}</th></tr></thead>
    <tbody>
    @forelse($gaps as $gap)
        <tr><td><code>{{ $gap->data_type }}</code></td><td><x-dt :value="$gap->started_at" /></td><td>@if($gap->ended_at)<x-dt :value="$gap->ended_at" />@else<span class="badge text-bg-warning">{{ __('open') }}</span>@endif</td>
            <td>{{ \App\Support\Format::duration($gap->ended_at ? (int) $gap->started_at->diffInSeconds($gap->ended_at, true) : (int) $gap->started_at->diffInSeconds(now(), true)) }}</td>
            <td>{{ $gap->reason }} @unless($gap->reconstructable)<span class="badge text-bg-secondary">{{ __('not reconstructable') }}</span>@endunless</td></tr>
    @empty
        <tr><td colspan="5" class="text-success">{{ __('No data gaps') }}</td></tr>
    @endforelse
    </tbody>
</table>
