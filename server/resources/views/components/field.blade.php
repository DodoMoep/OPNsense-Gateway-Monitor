@props(['name', 'label', 'type' => 'text', 'value' => null, 'help' => null, 'required' => false, 'col' => 'col-md-6'])
<div class="{{ $col }} mb-3">
    <label class="form-label" for="f-{{ $name }}">{{ $label }}@if($required) <span class="text-danger">*</span>@endif</label>
    @if($type === 'textarea')
        <textarea id="f-{{ $name }}" name="{{ $name }}" {{ $attributes->merge(['class' => 'form-control'.($errors->has($name) ? ' is-invalid' : '')]) }} rows="3">{{ old($name, $value) }}</textarea>
    @else
        <input id="f-{{ $name }}" type="{{ $type }}" name="{{ $name }}" value="{{ $type === 'password' ? '' : old($name, $value) }}" @if($required) required @endif {{ $attributes->merge(['class' => 'form-control'.($errors->has($name) ? ' is-invalid' : '')]) }}>
    @endif
    @error($name)<div class="invalid-feedback">{{ $message }}</div>@enderror
    @if($help)<div class="form-text">{{ $help }}</div>@endif
</div>
