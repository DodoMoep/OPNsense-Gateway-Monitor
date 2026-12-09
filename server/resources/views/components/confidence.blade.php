@props(['value' => null])
<span class="badge rounded-pill border border-{{ \App\Support\Format::confidenceClass($value) }} text-{{ \App\Support\Format::confidenceClass($value) }}" data-bs-toggle="tooltip" title="{{ __('confidence_help.'.($value ?? 'unknown')) }}">{{ __('confidence.'.($value ?? 'unknown')) }}</span>
