<form method="POST" action="{{ $action }}" class="row g-2">
    @csrf @if($method !== 'POST') @method($method) @endif
    <div class="col-md-6"><label class="form-label small">{{ __('Name') }}</label><input name="name" class="form-control form-control-sm" value="{{ $recipient->name }}" required></div>
    <div class="col-md-6"><label class="form-label small">{{ __('E-mail') }}</label><input type="email" name="email" class="form-control form-control-sm" value="{{ $recipient->email }}" required></div>
    <div class="col-md-6"><label class="form-label small">{{ __('Customer') }}</label>
        <select name="customer_id" class="form-select form-select-sm" @if($recipient->exists && !$unrestricted) disabled @endif>
            @if($unrestricted)<option value="">{{ __('global (internal)') }}</option>@endif
            @foreach($customers as $c)<option value="{{ $c->id }}" @selected((int) $recipient->customer_id === $c->id)>{{ $c->name }}</option>@endforeach
        </select></div>
    <div class="col-md-6"><label class="form-label small">{{ __('Site (optional)') }}</label>
        <select name="site_id" class="form-select form-select-sm"><option value="">{{ __('all sites') }}</option>
            @foreach($sites as $s)<option value="{{ $s->id }}" @selected((int) $recipient->site_id === $s->id)>{{ $s->customer->name }} / {{ $s->name }}</option>@endforeach
        </select></div>
    <div class="col-md-4"><label class="form-label small">{{ __('Language') }}</label>
        <select name="locale" class="form-select form-select-sm">@foreach(['de' => 'Deutsch', 'en' => 'English'] as $code => $label)<option value="{{ $code }}" @selected($recipient->locale === $code)>{{ $label }}</option>@endforeach</select></div>
    <div class="col-md-8"><label class="form-label small">{{ __('Time zone') }}</label>
        <select name="timezone" class="form-select form-select-sm"><option value="">{{ __('site/customer default') }}</option>
            @foreach($timezones as $tz)<option value="{{ $tz }}" @selected($recipient->timezone === $tz)>{{ $tz }}</option>@endforeach
        </select></div>
    <x-check name="is_enabled" :label="__('Enabled')" :checked="$recipient->is_enabled ?? true" col="col-12" />
    <div class="col-12"><button class="btn btn-sm btn-primary">{{ __('Save') }}</button></div>
</form>
