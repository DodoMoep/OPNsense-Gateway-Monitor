<form method="POST" action="{{ $action }}" class="row g-2">
    @csrf @if($method !== 'POST') @method($method) @endif
    <div class="col-md-6"><label class="form-label small">{{ __('Name') }}</label><input name="name" class="form-control form-control-sm" value="{{ $group->name }}" required placeholder="{{ __('e.g. On-call') }}"></div>
    <div class="col-md-6"><label class="form-label small">{{ __('Customer') }}</label>
        <select name="customer_id" class="form-select form-select-sm" @if($group->exists && !$unrestricted) disabled @endif>
            @if($unrestricted)<option value="">{{ __('global (internal)') }}</option>@endif
            @foreach($customers as $c)<option value="{{ $c->id }}" @selected((int) $group->customer_id === $c->id)>{{ $c->name }}</option>@endforeach
        </select></div>
    <div class="col-12"><label class="form-label small">{{ __('Description') }}</label><input name="description" class="form-control form-control-sm" value="{{ $group->description }}"></div>
    <div class="col-12"><label class="form-label small">{{ __('Members') }}</label>
        <select name="members[]" class="form-select form-select-sm" multiple size="6">
            @php($memberIds = $group->exists ? $group->members->pluck('id')->all() : [])
            @foreach($recipients as $r)<option value="{{ $r->id }}" @selected(in_array($r->id, $memberIds, true))>{{ $r->name }} &lt;{{ $r->email }}&gt;{{ $r->customer ? ' ('.$r->customer->name.')' : '' }}</option>@endforeach
        </select>
        <div class="form-text">{{ __('Only recipients of the same customer or global recipients are accepted.') }}</div></div>
    <div class="col-12"><button class="btn btn-sm btn-primary">{{ __('Save') }}</button></div>
</form>
