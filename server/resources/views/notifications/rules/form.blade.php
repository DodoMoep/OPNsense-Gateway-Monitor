@extends('layouts.app')
@section('title', $rule->exists ? __('Edit rule') : __('New rule'))
@section('content')
@include('notifications._nav')
@php
    $windows = old('windows', $rule->time_windows['windows'] ?? []);
    $steps = $rule->escalationSteps();
    $sel = fn (string $field, $current) => old($field, $current);
@endphp
<form method="POST" action="{{ $rule->exists ? route('notifications.rules.update', $rule) : route('notifications.rules.store') }}">
    @csrf @if($rule->exists) @method('PUT') @endif
    <div class="row g-3">
        <div class="col-xl-6">
            <x-card :title="__('Rule')" icon="list-check">
                <div class="row">
                    <x-field name="name" :label="__('Name')" :value="$rule->name" :required="true" />
                    <x-check name="is_enabled" :label="__('Enabled')" :checked="$rule->is_enabled" />
                    <x-field name="description" :label="__('Description')" type="textarea" :value="$rule->description" col="col-12" />
                </div>
            </x-card>
            <x-card :title="__('Scope')" icon="crosshairs">
                <div class="row g-2">
                    <div class="col-md-6"><label class="form-label">{{ __('Customer') }}</label>
                        <select name="customer_id" class="form-select" @if($rule->exists && !$unrestricted) disabled @endif>
                            @if($unrestricted)<option value="">{{ __('global (all customers)') }}</option>@endif
                            @foreach($customers as $c)<option value="{{ $c->id }}" @selected((string) $sel('customer_id', $rule->customer_id) === (string) $c->id)>{{ $c->name }}</option>@endforeach
                        </select></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Site') }}</label>
                        <select name="site_id" class="form-select"><option value="">{{ __('all') }}</option>
                            @foreach($sites as $s)<option value="{{ $s->id }}" @selected((string) $sel('site_id', $rule->site_id) === (string) $s->id)>{{ $s->customer->name }} / {{ $s->name }}</option>@endforeach
                        </select></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Firewall') }}</label>
                        <select name="firewall_id" class="form-select"><option value="">{{ __('all') }}</option>
                            @foreach($firewalls as $f)<option value="{{ $f->id }}" @selected((string) $sel('firewall_id', $rule->firewall_id) === (string) $f->id)>{{ $f->name }}</option>@endforeach
                        </select></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Collector') }}</label>
                        <select name="collector_id" class="form-select"><option value="">{{ __('all') }}</option>
                            @foreach($collectors as $c)<option value="{{ $c->id }}" @selected((string) $sel('collector_id', $rule->collector_id) === (string) $c->id)>{{ $c->name }}</option>@endforeach
                        </select></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Gateway') }}</label>
                        <select name="gateway_id" class="form-select"><option value="">{{ __('all') }}</option>
                            @foreach($gateways as $g)<option value="{{ $g->id }}" @selected((string) $sel('gateway_id', $rule->gateway_id) === (string) $g->id)>{{ $g->firewall?->name }} / {{ $g->name }}</option>@endforeach
                        </select></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Gateway group') }}</label>
                        <select name="gateway_group_id" class="form-select"><option value="">{{ __('all') }}</option>
                            @foreach($groups as $g)<option value="{{ $g->id }}" @selected((string) $sel('gateway_group_id', $rule->gateway_group_id) === (string) $g->id)>{{ $g->firewall?->name }} / {{ $g->name }}</option>@endforeach
                        </select></div>
                </div>
                @foreach(['site_id', 'firewall_id', 'gateway_id', 'gateway_group_id', 'collector_id', 'customer_id'] as $f)@error($f)<div class="text-danger small">{{ $message }}</div>@enderror @endforeach
            </x-card>
            <x-card :title="__('Events')" icon="bolt">
                <div class="row g-2">
                    <div class="col-md-8"><label class="form-label">{{ __('Event types') }} <span class="text-body-secondary small">({{ __('none selected = all') }})</span></label>
                        <select name="event_types[]" class="form-select" multiple size="10">
                            @foreach($eventTypes as $t)<option value="{{ $t }}" @selected(in_array($t, old('event_types', $rule->event_types ?? []), true))>{{ __('event.'.$t) }}</option>@endforeach
                        </select></div>
                    <div class="col-md-4"><label class="form-label">{{ __('Minimum severity') }}</label>
                        <select name="min_severity" class="form-select">@foreach(['info', 'warning', 'critical'] as $s)<option value="{{ $s }}" @selected($sel('min_severity', $rule->min_severity) === $s)>{{ __('severity.'.$s) }}</option>@endforeach</select>
                        <div class="form-text">{{ __('Recoveries always follow their problem.') }}</div></div>
                </div>
            </x-card>
            <x-card :title="__('Timing and correlation')" icon="stopwatch">
                <div class="row">
                    <x-field name="min_duration_seconds" :label="__('Minimum duration of the disturbance (s)')" type="number" :value="$rule->min_duration_seconds" min="0" :required="true" />
                    <x-field name="repeat_interval_minutes" :label="__('Repeat interval (min, 0 = off)')" type="number" :value="intdiv((int) $rule->repeat_interval_seconds, 60)" min="0" />
                    <x-check name="correlation_enabled" :label="__('Correlate events into one message')" :checked="$rule->correlation_enabled" />
                    <x-field name="correlation_window_seconds" :label="__('Correlation window (s, empty = global setting)')" type="number" :value="$rule->correlation_window_seconds" min="0" />
                    <x-check name="immediate_critical" :label="__('Send critical events immediately (without correlation window)')" :checked="$rule->immediate_critical" col="col-12" />
                    <x-check name="respect_maintenance" :label="__('Suppress during maintenance windows')" :checked="$rule->respect_maintenance" />
                    <x-check name="notify_recovery" :label="__('All-clear message after recovery')" :checked="$rule->notify_recovery" />
                    <x-check name="send_offline_summary" :label="__('Summary after offline phase')" :checked="$rule->send_offline_summary" />
                    <x-check name="include_historical" :label="__('Also send late (historical) events individually')" :checked="$rule->include_historical" />
                </div>
            </x-card>
        </div>
        <div class="col-xl-6">
            <x-card :title="__('Recipients')" icon="address-book">
                @include('notifications._recipients-select', ['prefix' => 'recipients[0]', 'selected' => old('recipients.0', $assignments[0] ?? [])])
                <div class="row g-2 mt-2">
                    <div class="col-md-6"><label class="form-label">{{ __('Sending profile') }}</label>
                        <select name="transport_profile_id" class="form-select"><option value="">{{ __('Default profile (customer, then global)') }}</option>
                            @foreach($mailProfiles as $p)<option value="{{ $p->id }}" @selected((string) $sel('transport_profile_id', $rule->transport_profile_id) === (string) $p->id)>{{ $p->name }} ({{ strtoupper($p->method) }}{{ $p->customer_id ? '' : ', '.__('global') }})</option>@endforeach
                        </select>@error('transport_profile_id')<div class="text-danger small">{{ $message }}</div>@enderror</div>
                    <div class="col-md-6"><label class="form-label">{{ __('Webhooks') }}</label>
                        <select name="webhooks[]" class="form-select" multiple size="3">
                            @foreach($webhookProfiles as $p)<option value="{{ $p->id }}" @selected(in_array($p->id, old('webhooks', $rule->exists ? $rule->webhooks->pluck('id')->all() : [])))>{{ $p->name }}</option>@endforeach
                        </select></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Template set') }}</label>
                        <input name="template_set" class="form-control" list="template-sets" value="{{ $sel('template_set', $rule->template_set) }}" placeholder="default">
                        <datalist id="template-sets">@foreach($templateSets as $t)<option value="{{ $t }}">@endforeach</datalist></div>
                    <div class="col-md-6"><label class="form-label">{{ __('Language') }}</label>
                        <select name="locale" class="form-select"><option value="">{{ __('per recipient') }}</option>
                            @foreach(['de' => 'Deutsch', 'en' => 'English'] as $code => $label)<option value="{{ $code }}" @selected($sel('locale', $rule->locale) === $code)>{{ $label }}</option>@endforeach
                        </select></div>
                </div>
            </x-card>
            <x-card :title="__('Time windows')" icon="clock">
                <p class="small text-body-secondary">{{ __('Without time windows the rule is always active. Outside the windows initial messages are suppressed and sent once the window opens if the disturbance persists.') }}</p>
                @for($i = 0; $i < 3; $i++)
                    @php($w = $windows[$i] ?? [])
                    <div class="row g-2 align-items-end mb-2">
                        <div class="col-md-6">
                            @foreach([1 => __('Mon'), 2 => __('Tue'), 3 => __('Wed'), 4 => __('Thu'), 5 => __('Fri'), 6 => __('Sat'), 7 => __('Sun')] as $d => $label)
                                <label class="me-1 small"><input type="checkbox" name="windows[{{ $i }}][days][]" value="{{ $d }}" @checked(in_array($d, array_map('intval', $w['days'] ?? []), true))> {{ $label }}</label>
                            @endforeach
                        </div>
                        <div class="col-3"><input type="time" name="windows[{{ $i }}][from]" class="form-control form-control-sm" value="{{ $w['from'] ?? '' }}"></div>
                        <div class="col-3"><input type="time" name="windows[{{ $i }}][to]" class="form-control form-control-sm" value="{{ $w['to'] ?? '' }}"></div>
                    </div>
                @endfor
                <label class="form-label small">{{ __('Time zone') }}</label>
                <select name="window_timezone" class="form-select form-select-sm">
                    @foreach($timezones as $tz)<option value="{{ $tz }}" @selected(($rule->time_windows['timezone'] ?? auth()->user()->displayTimezone()) === $tz)>{{ $tz }}</option>@endforeach
                </select>
            </x-card>
            <x-card :title="__('Escalation')" icon="arrow-up-right-dots">
                <p class="small text-body-secondary">{{ __('An escalation step is sent once if the disturbance still persists after the given time (counted from its start).') }}</p>
                @for($i = 0; $i < $maxSteps; $i++)
                    @php($step = $steps[$i] ?? null)
                    <div class="border rounded p-2 mb-2">
                        <div class="row g-2 mb-2">
                            <div class="col-md-4"><label class="form-label small">{{ __('Step :n after (min)', ['n' => $i + 1]) }}</label>
                                <input type="number" min="1" name="steps[{{ $i }}][after_minutes]" class="form-control form-control-sm" value="{{ old('steps.'.$i.'.after_minutes', $step ? intdiv($step['after_seconds'], 60) : '') }}"></div>
                            <div class="col-md-8"><label class="form-label small">{{ __('Webhooks') }}</label>
                                <select name="steps[{{ $i }}][webhooks][]" class="form-select form-select-sm" multiple size="2">
                                    @foreach($webhookProfiles as $p)<option value="{{ $p->id }}" @selected(in_array($p->id, $step['webhook_profile_ids'] ?? [], true))>{{ $p->name }}</option>@endforeach
                                </select></div>
                        </div>
                        @include('notifications._recipients-select', ['prefix' => 'recipients['.($i + 1).']', 'selected' => old('recipients.'.($i + 1), $assignments[$i + 1] ?? [])])
                    </div>
                @endfor
            </x-card>
        </div>
    </div>
    <div class="d-flex gap-2 mb-4">
        <button class="btn btn-primary">{{ __('Save') }}</button>
        <a class="btn btn-outline-secondary" href="{{ route('notifications.rules.index') }}">{{ __('Cancel') }}</a>
    </div>
</form>
@endsection
