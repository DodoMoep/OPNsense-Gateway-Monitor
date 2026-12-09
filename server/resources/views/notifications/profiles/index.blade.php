@extends('layouts.app')
@section('title', __('Sending profiles'))
@section('content')
@include('notifications._nav')
<x-card :flush="true">
    <x-slot:actions>@if($canManage)<a class="btn btn-sm btn-primary" href="{{ route('notifications.profiles.create') }}"><i class="fa-solid fa-plus"></i> {{ __('New profile') }}</a>@endif</x-slot:actions>
    <table class="table table-sm table-hover mb-0">
        <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Method') }}</th><th>{{ __('Customer') }}</th><th>{{ __('Sender / target') }}</th><th>{{ __('Last success') }}</th><th>{{ __('Last error') }}</th><th></th></tr></thead>
        <tbody>
        @forelse($profiles as $p)
            @php($cfg = $p->safeConfig())
            <tr class="{{ $p->is_enabled ? '' : 'text-body-secondary' }}">
                <td>{{ $p->name }}
                    @if($p->is_default)<span class="badge text-bg-primary">{{ __('default') }}</span>@endif
                    @unless($p->is_enabled)<span class="badge text-bg-secondary">{{ __('disabled') }}</span>@endunless
                    @if($p->fallback)<div class="small text-body-secondary">{{ __('Fallback') }}: {{ $p->fallback->name }}</div>@endif</td>
                <td>{{ ['smtp' => 'SMTP', 'graph' => 'Microsoft Graph', 'webhook' => 'Webhook'][$p->method] ?? $p->method }}
                    @if($p->method === 'smtp' && ($cfg['encryption'] ?? '') === 'none' && empty($cfg['use_server_settings']))<span class="badge text-bg-warning" title="{{ __('Unencrypted connection') }}"><i class="fa-solid fa-lock-open"></i></span>@endif</td>
                <td class="small">{{ $p->customer?->name ?? __('global') }}</td>
                <td class="small text-break">
                    @if($p->method === 'smtp'){{ !empty($cfg['use_server_settings']) ? __('server mail settings (.env)') : ($cfg['host'] ?? '').':'.($cfg['port'] ?? '') }} · {{ $p->from_address ?: config('mail.from.address') }}
                    @elseif($p->method === 'graph'){{ $cfg['sender'] ?? '' }} · Tenant {{ $cfg['tenant_id'] ?? '' }}
                    @else{{ preg_replace('/\?.*/', '?…', (string) ($cfg['url'] ?? '')) }}@endif
                </td>
                <td class="small"><x-dt :value="$p->last_success_at" /></td>
                <td class="small">@if($p->last_error_at)<x-dt :value="$p->last_error_at" /><div class="text-danger">{{ \Illuminate\Support\Str::limit($p->last_error, 120) }}</div>@else – @endif</td>
                <td class="text-nowrap">
                    @if($canTest)<button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#test-{{ $p->id }}" title="{{ __('Test') }}"><i class="fa-solid fa-vial"></i></button>@endif
                    @if($canManage)
                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('notifications.profiles.edit', $p) }}"><i class="fa-solid fa-pen"></i></a>
                        <x-delete-button :action="route('notifications.profiles.destroy', $p)" label="" />
                    @endif
                </td>
            </tr>
            @if($canTest)
            <tr class="collapse" id="test-{{ $p->id }}"><td colspan="7">
                <form method="POST" action="{{ route('notifications.profiles.test', $p) }}" class="row g-2 align-items-end">
                    @csrf
                    @if($p->isMail())
                    <div class="col-md-5"><label class="form-label small">{{ __('Test recipient') }}</label>
                        <input type="email" name="address" class="form-control form-control-sm" list="test-addresses" value="{{ auth()->user()->email }}"></div>
                    @endif
                    <div class="col-md-2"><label class="form-label small">{{ __('Language') }}</label>
                        <select name="locale" class="form-select form-select-sm"><option value="de">DE</option><option value="en">EN</option></select></div>
                    <div class="col-md-5 d-flex gap-2">
                        <button class="btn btn-sm btn-primary" name="mode" value="send"><i class="fa-solid fa-paper-plane"></i> {{ __('Send test message') }}</button>
                        <button class="btn btn-sm btn-outline-secondary" name="mode" value="probe"><i class="fa-solid fa-plug"></i> {{ __('Check connection only') }}</button>
                    </div>
                    @error('address')<div class="col-12 text-danger small">{{ $message }}</div>@enderror
                </form>
            </td></tr>
            @endif
        @empty
            <tr><td colspan="7" class="text-body-secondary">{{ __('No sending profiles') }}</td></tr>
        @endforelse
        </tbody>
    </table>
    <datalist id="test-addresses">@foreach($recipientAddresses as $a)<option value="{{ $a }}">@endforeach</datalist>
</x-card>
<x-card :title="__('Notes')" icon="circle-info">
    <ul class="small mb-0">
        <li>{{ __('Credentials are stored encrypted and are never shown again. Leave a secret field empty to keep the stored value.') }}</li>
        <li>{{ __('Resolution order: profile of the rule → default profile of the customer → global default profile.') }}</li>
        <li>{{ __('A fallback profile is only used after a definite failure, never after an unclear send (no double delivery).') }}</li>
        <li>{{ __('Microsoft Graph: see docs/notifications-graph.md for the Entra app registration and the restriction to the sending mailboxes (Exchange Online application RBAC).') }}</li>
    </ul>
</x-card>
@endsection
