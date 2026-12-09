<table class="table table-sm table-hover mb-0">
    <thead><tr><th>{{ __('Start') }}</th><th>{{ __('Scope') }}</th><th>{{ __('Incident') }}</th><th>{{ __('Severity') }}</th><th>{{ __('Status') }}</th></tr></thead>
    <tbody>
    @forelse($incidents as $i)
        <tr>
            <td class="text-nowrap"><x-dt :value="$i->opened_at" /></td>
            <td class="small">{{ $i->customer?->name ?? __('System') }}@if($i->site) / {{ $i->site->name }}@endif @if($i->firewall) / {{ $i->firewall->name }}@endif @if($i->collector) / {{ $i->collector->name }}@endif</td>
            <td><a href="{{ route('notifications.incidents.show', $i->uuid) }}">{{ \Illuminate\Support\Str::limit($i->title, 90) }}</a>
                @if($i->kind !== 'incident')<span class="badge text-bg-light">{{ __('incident_kind.'.$i->kind) }}</span>@endif
                @if($i->is_historical)<span class="badge text-bg-secondary">{{ __('historical') }}</span>@endif</td>
            <td><span class="badge text-bg-{{ ['critical' => 'danger', 'warning' => 'warning', 'info' => 'info'][$i->severity] ?? 'secondary' }}">{{ __('severity.'.$i->severity) }}</span></td>
            <td><x-state :value="$i->status" /></td>
        </tr>
    @empty
        <tr><td colspan="5" class="text-body-secondary small">{{ $empty }}</td></tr>
    @endforelse
    </tbody>
</table>
