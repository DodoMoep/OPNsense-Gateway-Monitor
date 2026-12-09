@extends('layouts.app')
@section('title', __('Sites'))
@section('content')
<x-card :flush="true">
    <x-slot:actions>@can('sites.manage')<a href="{{ route('sites.create') }}" class="btn btn-sm btn-primary"><i class="fa-solid fa-plus"></i> {{ __('New site') }}</a>@endcan</x-slot:actions>
    <table class="table table-hover mb-0" data-datatable>
        <thead><tr><th>{{ __('Customer') }}</th><th>{{ __('Code') }}</th><th>{{ __('Name') }}</th><th>{{ __('Time zone') }}</th><th>{{ __('Status') }}</th><th class="text-end">{{ __('Firewalls') }}</th><th class="text-end">{{ __('Collectors') }}</th></tr></thead>
        <tbody>
        @foreach($sites as $site)
            <tr>
                <td>{{ $site->customer->name }}</td><td>{{ $site->code }}</td>
                <td><a href="{{ route('sites.show', $site) }}">{{ $site->name }}</a></td>
                <td>{{ $site->effectiveTimezone() }}</td><td><x-state :value="$site->status" /></td>
                <td class="text-end">{{ $site->firewalls_count }}</td><td class="text-end">{{ $site->collectors_count }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</x-card>
@endsection
