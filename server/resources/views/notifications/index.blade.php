@extends('layouts.app')
@section('title', __('Notifications'))
@section('content')
<div class="row g-3">
    <div class="col-xl-5">
        <x-card :title="__('Channels')" icon="paper-plane" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Type') }}</th><th>{{ __('Customer') }}</th><th>{{ __('Target') }}</th><th></th></tr></thead>
                <tbody>
                @forelse($channels as $ch)
                    <tr>
                        <td>{{ $ch->name }} @unless($ch->is_enabled)<span class="badge text-bg-secondary">{{ __('disabled') }}</span>@endunless</td>
                        <td>{{ $ch->type === 'email' ? 'SMTP' : 'Webhook' }}</td>
                        <td>{{ $ch->customer?->name ?? __('global') }}</td>
                        <td class="small">{{ $ch->type === 'email' ? implode(', ', $ch->safeConfig()['recipients'] ?? []) : ($ch->safeConfig()['url'] ?? '') }}</td>
                        <td class="text-nowrap">@if($canManage)
                            <form method="POST" action="{{ route('notifications.channels.test', $ch) }}" class="d-inline">@csrf<button class="btn btn-sm btn-outline-secondary" title="{{ __('Send test') }}"><i class="fa-solid fa-vial"></i></button></form>
                            <x-delete-button :action="route('notifications.channels.destroy', $ch)" label="" />
                        @endif</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-body-secondary">{{ __('No channels') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-card>
        @if($canManage)
        <x-card :title="__('New channel')" icon="plus">
            <form method="POST" action="{{ route('notifications.channels.store') }}" class="row g-2">
                @csrf
                <div class="col-md-6"><label class="form-label">{{ __('Name') }}</label><input name="name" class="form-control" required></div>
                <div class="col-md-6"><label class="form-label">{{ __('Type') }}</label><select name="type" class="form-select"><option value="email">SMTP (E-Mail)</option><option value="webhook">HTTP Webhook</option></select></div>
                <div class="col-12"><label class="form-label">{{ __('Customer') }}</label><select name="customer_id" class="form-select">@role('super-admin')<option value="">{{ __('global') }}</option>@endrole @foreach($customers as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select></div>
                <div class="col-12" data-show-when="type=email"><label class="form-label">{{ __('Recipients') }}</label><input name="recipients" class="form-control" placeholder="noc@example.com, oncall@example.com"></div>
                <div class="col-md-8" data-show-when="type=webhook"><label class="form-label">URL</label><input name="url" type="url" class="form-control" placeholder="https://"></div>
                <div class="col-md-4" data-show-when="type=webhook"><label class="form-label">{{ __('HMAC secret') }}</label><input name="secret" type="password" class="form-control" autocomplete="new-password"></div>
                <input type="hidden" name="is_enabled" value="1">
                <div class="col-12"><button class="btn btn-primary">{{ __('Save') }}</button></div>
            </form>
        </x-card>
        @endif
    </div>
    <div class="col-xl-7">
        <x-card :title="__('Rules')" icon="filter" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Scope') }}</th><th>{{ __('Events') }}</th><th>{{ __('Timing') }}</th><th>{{ __('Channels') }}</th><th></th></tr></thead>
                <tbody>
                @forelse($rules as $rule)
                    <tr>
                        <td>{{ $rule->name }} @unless($rule->is_enabled)<span class="badge text-bg-secondary">{{ __('disabled') }}</span>@endunless</td>
                        <td class="small">{{ $rule->customer?->name ?? __('global') }}@if($rule->site) / {{ $rule->site->name }}@endif @if($rule->firewall) / {{ $rule->firewall->name }}@endif @if($rule->gateway) / {{ $rule->gateway->name }}@endif</td>
                        <td class="small">{{ $rule->event_types ? collect($rule->event_types)->map(fn ($t) => __('event.'.$t))->implode(', ') : __('all') }} (≥ {{ __('severity.'.$rule->min_severity) }})</td>
                        <td class="small">{{ __('min.') }} {{ $rule->min_duration_seconds }}s @if($rule->repeat_interval_seconds)· {{ __('repeat') }} {{ $rule->repeat_interval_seconds }}s @endif @if($rule->escalation_after_seconds)· {{ __('escalation') }} {{ $rule->escalation_after_seconds }}s → {{ $rule->escalationChannel?->name }}@endif
                            @if($rule->notify_recovery)· {{ __('recovery') }}@endif @if($rule->include_historical)· {{ __('historical') }}@endif @if($rule->send_offline_summary)· {{ __('offline summary') }}@endif</td>
                        <td class="small">{{ $rule->channels->pluck('name')->implode(', ') }}</td>
                        <td>@if($canManage)<x-delete-button :action="route('notifications.rules.destroy', $rule)" label="" />@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-body-secondary">{{ __('No rules') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-card>
        @if($canManage)
        <x-card :title="__('New rule')" icon="plus">
            <form method="POST" action="{{ route('notifications.rules.store') }}" class="row g-2">
                @csrf
                <div class="col-md-6"><label class="form-label">{{ __('Name') }}</label><input name="name" class="form-control" required></div>
                <div class="col-md-6"><label class="form-label">{{ __('Customer') }}</label><select name="customer_id" class="form-select">@role('super-admin')<option value="">{{ __('global') }}</option>@endrole @foreach($customers as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select></div>
                <div class="col-md-4"><label class="form-label">{{ __('Site') }}</label><select name="site_id" class="form-select"><option value="">–</option>@foreach($sites as $s)<option value="{{ $s->id }}">{{ $s->customer->name }} / {{ $s->name }}</option>@endforeach</select></div>
                <div class="col-md-4"><label class="form-label">{{ __('Firewall') }}</label><select name="firewall_id" class="form-select"><option value="">–</option>@foreach($firewalls as $f)<option value="{{ $f->id }}">{{ $f->name }}</option>@endforeach</select></div>
                <div class="col-md-4"><label class="form-label">{{ __('Gateway') }}</label><select name="gateway_id" class="form-select"><option value="">–</option>@foreach($gateways as $g)<option value="{{ $g->id }}">{{ $g->firewall?->name }} / {{ $g->name }}</option>@endforeach</select></div>
                <div class="col-md-8"><label class="form-label">{{ __('Event types (none = all)') }}</label><select name="event_types[]" class="form-select" multiple size="6">@foreach($eventTypes as $t)<option value="{{ $t }}">{{ __('event.'.$t) }}</option>@endforeach</select></div>
                <div class="col-md-4"><label class="form-label">{{ __('Channels') }}</label><select name="channels[]" class="form-select" multiple size="6" required>@foreach($channels as $ch)<option value="{{ $ch->id }}">{{ $ch->name }}</option>@endforeach</select></div>
                <div class="col-md-3"><label class="form-label">{{ __('Min. severity') }}</label><select name="min_severity" class="form-select">@foreach(['info', 'warning', 'critical'] as $s)<option value="{{ $s }}" @selected($s === 'warning')>{{ __('severity.'.$s) }}</option>@endforeach</select></div>
                <div class="col-md-3"><label class="form-label">{{ __('Min. duration (s)') }}</label><input type="number" name="min_duration_seconds" class="form-control" value="{{ config('ogm.notifications.default_min_duration_seconds') }}" min="0"></div>
                <div class="col-md-3"><label class="form-label">{{ __('Repeat every (s, 0 = off)') }}</label><input type="number" name="repeat_interval_seconds" class="form-control" value="0" min="0"></div>
                <div class="col-md-3"><label class="form-label">{{ __('Escalate after (s)') }}</label><input type="number" name="escalation_after_seconds" class="form-control" min="60"></div>
                <div class="col-md-4"><label class="form-label">{{ __('Escalation channel') }}</label><select name="escalation_channel_id" class="form-select"><option value="">–</option>@foreach($channels as $ch)<option value="{{ $ch->id }}">{{ $ch->name }}</option>@endforeach</select></div>
                <div class="col-md-8 d-flex flex-wrap gap-3 align-items-end">
                    <x-check name="notify_recovery" :label="__('Notify recovery')" :checked="true" col="" />
                    <x-check name="include_historical" :label="__('Alert historical events')" :checked="false" col="" />
                    <x-check name="send_offline_summary" :label="__('Offline summary')" :checked="true" col="" />
                    <x-check name="is_enabled" :label="__('Enabled')" :checked="true" col="" />
                </div>
                <div class="col-12"><button class="btn btn-primary">{{ __('Save') }}</button></div>
            </form>
        </x-card>
        @endif
        <x-card :title="__('Deliveries')" icon="envelope" :flush="true">
            <table class="table table-sm mb-0" data-datatable data-order='[[0,"desc"]]' data-page-length="10">
                <thead><tr><th>{{ __('Scheduled') }}</th><th>{{ __('Channel') }}</th><th>{{ __('Kind') }}</th><th>{{ __('Subject') }}</th><th>{{ __('Status') }}</th></tr></thead>
                <tbody>@foreach($deliveries as $d)<tr><td><x-dt :value="$d->scheduled_for" /></td><td>{{ $d->channel?->name }}</td><td>{{ $d->kind }}</td><td class="small">@if($d->event)<a href="{{ route('events.show', $d->event) }}">{{ \Illuminate\Support\Str::limit($d->subject ?? $d->event->summary, 80) }}</a>@else{{ $d->subject }}@endif</td>
                    <td><x-state :value="$d->status" :label="$d->status.($d->suppression_reason ? ' ('.$d->suppression_reason.')' : '')" />@if($d->error)<i class="fa-solid fa-circle-info" data-bs-toggle="tooltip" title="{{ $d->error }}"></i>@endif</td></tr>@endforeach</tbody>
            </table>
        </x-card>
    </div>
</div>
@endsection
