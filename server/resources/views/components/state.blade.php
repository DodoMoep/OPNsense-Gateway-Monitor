@props(['value' => null, 'label' => null])
<span {{ $attributes->merge(['class' => 'badge text-bg-'.\App\Support\Format::stateClass($value)]) }}>{{ $label ?? __('state.'.($value ?? 'unknown')) }}</span>
