@extends('layouts.app')
@section('title', __('Audit log'))
@section('content')
<x-card :flush="true">
    <table class="table table-sm table-hover mb-0" data-datatable data-order='[[0,"desc"]]' data-page-length="50">
        <thead><tr><th>{{ __('Time') }}</th><th>{{ __('User') }}</th><th>{{ __('Action') }}</th><th>{{ __('Object') }}</th><th>{{ __('Changes') }}</th><th>IP</th></tr></thead>
        <tbody>@foreach($logs as $log)<tr><td><x-dt :value="$log->created_at" /></td><td>{{ $log->user?->name ?? '–' }}</td><td><code>{{ $log->action }}</code></td><td>{{ $log->subject_type }} #{{ $log->subject_id }}</td><td class="small"><code>{{ \Illuminate\Support\Str::limit(json_encode($log->changes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 200) }}</code></td><td>{{ $log->ip_address }}</td></tr>@endforeach</tbody>
    </table>
</x-card>
@endsection
