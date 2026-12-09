@props(['label', 'value', 'icon' => 'circle', 'variant' => 'primary', 'href' => null])
<div class="col">
    <div class="card ogm-kpi h-100 border-{{ $variant }}">
        <div class="card-body d-flex align-items-center gap-3">
            <i class="fa-solid fa-{{ $icon }} fa-2x text-{{ $variant }}"></i>
            <div>
                <div class="value">@if($href)<a href="{{ $href }}" class="text-reset text-decoration-none">{{ $value }}</a>@else{{ $value }}@endif</div>
                <div class="text-body-secondary small">{{ $label }}</div>
            </div>
        </div>
    </div>
</div>
