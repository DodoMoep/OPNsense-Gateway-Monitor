@extends('layouts.app')
@section('title', __('Reports'))
@section('content')
@include('notifications._nav')
<x-card :title="__('Scheduled reports')" icon="calendar" :flush="true">
    <x-slot:actions>@if($canManage)<a class="btn btn-sm btn-primary" href="{{ route('notifications.reports.create') }}"><i class="fa-solid fa-plus"></i> {{ __('New report') }}</a>@endif</x-slot:actions>
    <table class="table table-sm table-hover mb-0">
        <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Scope') }}</th><th>{{ __('Interval') }}</th><th>{{ __('Formats') }}</th><th>{{ __('Next run') }}</th><th>{{ __('Last run') }}</th><th></th></tr></thead>
        <tbody>
        @forelse($schedules as $s)
            <tr class="{{ $s->is_enabled ? '' : 'text-body-secondary' }}">
                <td>{{ $s->name }} @unless($s->is_enabled)<span class="badge text-bg-secondary">{{ __('disabled') }}</span>@endunless</td>
                <td class="small">{{ $s->customer?->name ?? __('all customers') }}@if($s->site) / {{ $s->site->name }}@endif @if($s->firewall) / {{ $s->firewall->name }}@endif @if($s->gateway) / {{ $s->gateway->name }}@endif</td>
                <td>{{ __('interval.'.$s->interval) }} · {{ $s->send_time }} ({{ $s->timezone }})</td>
                <td>{{ strtoupper(implode(', ', $s->formats ?? [])) }}</td>
                <td><x-dt :value="$s->next_run_at" /></td>
                <td><x-dt :value="$s->last_run_at" /></td>
                <td class="text-nowrap">
                    @if($canGenerate)<button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#gen-{{ $s->id }}" title="{{ __('Generate now') }}"><i class="fa-solid fa-play"></i></button>@endif
                    @if($canManage)
                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('notifications.reports.edit', $s) }}"><i class="fa-solid fa-pen"></i></a>
                        <x-delete-button :action="route('notifications.reports.destroy', $s)" label="" />
                    @endif
                </td>
            </tr>
            @if($canGenerate)
            <tr class="collapse" id="gen-{{ $s->id }}"><td colspan="7">
                <form method="POST" action="{{ route('notifications.reports.generate', $s) }}" class="row g-2 align-items-end">
                    @csrf
                    <div class="col-md-4"><label class="form-label small">{{ __('Test recipient (optional)') }}</label><input type="email" name="address" class="form-control form-control-sm" value="{{ auth()->user()->email }}"></div>
                    <div class="col-md-8 d-flex gap-2 flex-wrap">
                        <button class="btn btn-sm btn-outline-secondary" name="mode" value="download">{{ __('Generate (previous period, test)') }}</button>
                        <button class="btn btn-sm btn-outline-primary" name="mode" value="address">{{ __('Generate and send to test recipient') }}</button>
                        @if($canManage)<button class="btn btn-sm btn-primary" name="mode" value="recipients" data-confirm="{{ __('Send the report for the previous period to all configured recipients now?') }}">{{ __('Send to recipients now') }}</button>@endif
                    </div>
                    @foreach(['address', 'mode'] as $f)@error($f)<div class="col-12 text-danger small">{{ $message }}</div>@enderror @endforeach
                </form>
            </td></tr>
            @endif
        @empty
            <tr><td colspan="7" class="text-body-secondary">{{ __('No scheduled reports') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</x-card>
<x-card :title="__('Generated reports')" icon="file-lines" :flush="true">
    <table class="table table-sm mb-0">
        <thead><tr><th>#</th><th>{{ __('Report') }}</th><th>{{ __('Period') }}</th><th>{{ __('Status') }}</th><th>{{ __('Files') }}</th></tr></thead>
        <tbody>
        @forelse($runs as $run)
            <tr class="{{ session('report_run') === $run->id ? 'table-info' : '' }}">
                <td>{{ $run->id }}</td>
                <td>{{ $run->schedule?->name ?? '–' }} @if($run->is_test)<span class="badge text-bg-warning">{{ __('test') }}</span>@endif</td>
                <td class="small"><x-dt :value="$run->period_start" /> – <x-dt :value="$run->period_end" /></td>
                <td><x-state :value="$run->status" :label="__('run.'.$run->status)" />@if($run->error)<div class="small text-danger">{{ \Illuminate\Support\Str::limit($run->error, 120) }}</div>@endif</td>
                <td class="text-nowrap">
                    @if($run->summary)<a class="btn btn-sm btn-outline-secondary" href="{{ route('notifications.reports.runs.show', $run) }}" target="_blank" rel="noopener">HTML</a>@endif
                    @foreach($run->files ?? [] as $file)
                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('notifications.reports.runs.download', [$run, $file['format']]) }}">{{ strtoupper($file['format']) }}</a>
                    @endforeach
                </td>
            </tr>
        @empty
            <tr><td colspan="5" class="small text-body-secondary">{{ __('No reports generated yet') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</x-card>
@endsection
