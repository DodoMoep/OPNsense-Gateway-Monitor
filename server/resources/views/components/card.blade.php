@props(['title' => null, 'icon' => null, 'actions' => null, 'flush' => false])
<div {{ $attributes->merge(['class' => 'card mb-3']) }}>
    @if($title || $actions)
        <div class="card-header d-flex align-items-center justify-content-between gap-2">
            <span class="fw-semibold">@if($icon)<i class="fa-solid fa-{{ $icon }} me-1"></i>@endif{{ $title }}</span>
            @if($actions)<div class="d-flex gap-1 flex-wrap">{{ $actions }}</div>@endif
        </div>
    @endif
    <div class="{{ $flush ? '' : 'card-body' }}">{{ $slot }}</div>
</div>
