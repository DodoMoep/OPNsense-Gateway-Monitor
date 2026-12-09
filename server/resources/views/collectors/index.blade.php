@extends('layouts.app')
@section('title', __('Collectors'))
@section('refresh', '60')
@section('content')
<x-card :flush="true">
    <x-slot:actions>@can('collectors.manage')<a href="{{ route('collectors.create') }}" class="btn btn-sm btn-primary"><i class="fa-solid fa-plus"></i> {{ __('New collector') }}</a>@endcan</x-slot:actions>
    <div class="table-responsive">
    <table class="table table-sm table-hover mb-0" data-datatable>
        <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Customer / Site') }}</th><th>{{ __('Version') }}</th><th>{{ __('Status') }}</th><th>{{ __('Heartbeat') }}</th><th class="text-end">{{ __('Firewalls') }}</th><th class="text-end">{{ __('Pending') }}</th><th>{{ __('Oldest pending') }}</th><th class="text-end">{{ __('Buffer') }}</th><th>{{ __('Config') }}</th><th class="text-end">{{ __('Free disk') }}</th></tr></thead>
        <tbody>
        @foreach($collectors as $c)
            <tr>
                <td><a href="{{ route('collectors.show', $c) }}">{{ $c->name }}</a></td>
                <td>{{ $c->customer->name }} / {{ $c->site->name }}</td>
                <td>{{ $c->version ?? '–' }} <small class="text-body-secondary">{{ $c->architecture }}</small></td>
                <td><x-state :value="$c->status === 'active' ? $c->connectivity : $c->status" /> @if($c->health && $c->health !== 'ok')<span class="badge text-bg-warning">{{ $c->health }}</span>@endif</td>
                <td><x-dt :value="$c->last_heartbeat_at" /></td>
                <td class="text-end">{{ $c->firewalls_count }}</td>
                <td class="text-end">{{ number_format($c->pending_records) }}</td>
                <td><x-dt :value="$c->oldest_pending_at" /></td>
                <td class="text-end">{{ \App\Support\Format::bytes($c->buffer_bytes) }}</td>
                <td>{{ $c->applied_config_version ?? '–' }} / {{ $c->config_version }}</td>
                <td class="text-end">{{ \App\Support\Format::bytes($c->free_disk_bytes) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
</x-card>
@endsection
