@extends('layouts.app')
@section('title', __('Delivery log'))
@section('content')
@include('notifications._nav')
<x-card>
    <form method="GET" class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small">{{ __('Search') }}</label><input name="q" class="form-control form-control-sm" value="{{ $filters['q'] ?? '' }}" placeholder="{{ __('Subject, recipient, message ID, error') }}"></div>
        <div class="col-md-2"><label class="form-label small">{{ __('Status') }}</label>
            <select name="status" class="form-select form-select-sm"><option value="">{{ __('all') }}</option>@foreach($statuses as $s)<option value="{{ $s }}" @selected(($filters['status'] ?? '') === $s)>{{ __('delivery.'.$s) }}</option>@endforeach</select></div>
        <div class="col-md-2"><label class="form-label small">{{ __('Message') }}</label>
            <select name="kind" class="form-select form-select-sm"><option value="">{{ __('all') }}</option>@foreach($kinds as $k)<option value="{{ $k }}" @selected(($filters['kind'] ?? '') === $k)>{{ __('kind.'.$k) }}</option>@endforeach</select></div>
        <div class="col-md-1"><label class="form-label small">{{ __('Method') }}</label>
            <select name="method" class="form-select form-select-sm"><option value="">–</option>@foreach(['smtp', 'graph', 'webhook'] as $m)<option value="{{ $m }}" @selected(($filters['method'] ?? '') === $m)>{{ $m }}</option>@endforeach</select></div>
        <div class="col-md-2"><label class="form-label small">{{ __('Customer') }}</label>
            <select name="customer_id" class="form-select form-select-sm"><option value="">{{ __('all') }}</option>@foreach($customers as $c)<option value="{{ $c->id }}" @selected((string) ($filters['customer_id'] ?? '') === (string) $c->id)>{{ $c->name }}</option>@endforeach</select></div>
        <div class="col-md-2"><label class="form-label small">{{ __('Profile') }}</label>
            <select name="profile_id" class="form-select form-select-sm"><option value="">{{ __('all') }}</option>@foreach($profiles as $p)<option value="{{ $p->id }}" @selected((string) ($filters['profile_id'] ?? '') === (string) $p->id)>{{ $p->name }}</option>@endforeach</select></div>
        <div class="col-md-2"><label class="form-label small">{{ __('From') }}</label><input type="date" name="from" class="form-control form-control-sm" value="{{ $filters['from'] ?? '' }}"></div>
        <div class="col-md-2"><label class="form-label small">{{ __('To') }}</label><input type="date" name="to" class="form-control form-control-sm" value="{{ $filters['to'] ?? '' }}"></div>
        <div class="col-md-8 d-flex gap-2">
            <button class="btn btn-sm btn-primary"><i class="fa-solid fa-filter"></i> {{ __('Filter') }}</button>
            <a class="btn btn-sm btn-outline-secondary" href="{{ route('notifications.deliveries.index') }}">{{ __('Reset') }}</a>
            <a class="btn btn-sm btn-outline-secondary" href="{{ route('notifications.deliveries.export', request()->query()) }}"><i class="fa-solid fa-file-csv"></i> {{ __('Export CSV') }}</a>
        </div>
    </form>
</x-card>
<x-card :flush="true">
    <div class="table-responsive">
    <table class="table table-sm table-hover mb-0">
        <thead><tr><th>#</th><th>{{ __('Created') }}</th><th>{{ __('Message') }}</th><th>{{ __('Subject') }}</th><th>{{ __('Recipients') }}</th><th>{{ __('Profile') }}</th><th>{{ __('Attempts') }}</th><th>{{ __('Status') }}</th></tr></thead>
        <tbody>
        @forelse($deliveries as $d)
            <tr>
                <td><a href="{{ route('notifications.deliveries.show', $d) }}">{{ $d->id }}</a></td>
                <td class="text-nowrap small"><x-dt :value="$d->created_at" /></td>
                <td class="small">{{ __('kind.'.$d->kind) }} @if($d->is_test)<span class="badge text-bg-warning">{{ __('test') }}</span>@endif
                    <div class="text-body-secondary">{{ $d->customer?->name ?? __('System') }}</div></td>
                <td class="small">{{ \Illuminate\Support\Str::limit($d->subject ?? ($d->incident?->title ?? '–'), 90) }}</td>
                <td class="small text-break">{{ \Illuminate\Support\Str::limit(implode(', ', $d->allAddresses()), 80) ?: ($d->method === 'webhook' ? 'Webhook' : '–') }}</td>
                <td class="small">{{ $d->profile?->name ?? '–' }} <span class="text-body-secondary">{{ $d->method }}</span></td>
                <td>{{ $d->attempts }}</td>
                <td><x-state :value="$d->status" :label="__('delivery.'.$d->status)" />
                    @if($d->suppression_reason)<div class="small text-body-secondary">{{ __('reason.'.$d->suppression_reason) }}</div>@endif
                    @if($d->error && in_array($d->status, ['failed', 'delivery_unknown', 'retry_scheduled'], true))<div class="small text-danger">{{ \Illuminate\Support\Str::limit($d->error, 80) }}</div>@endif</td>
            </tr>
        @empty
            <tr><td colspan="8" class="text-body-secondary">{{ __('No messages') }}</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    <div class="p-2">{{ $deliveries->links() }}</div>
</x-card>
<p class="small text-body-secondary">{{ __('"Accepted" means the SMTP server or Microsoft Graph (HTTP 202) accepted the message; it is not a delivery confirmation. "Delivery unknown" means the connection broke while sending – the message may or may not have arrived.') }}</p>
@endsection
