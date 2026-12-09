@php($derived = \App\Ingestion\Analysis\GroupEvaluator::derive($group))
<div class="card h-100 {{ $group->present_in_config ? '' : 'opacity-50' }}">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><a href="{{ route('groups.show', $group) }}" class="fw-semibold">{{ $group->name }}</a> <small class="text-body-secondary">{{ $group->firewall->name }}</small></span>
        <x-state :value="$group->status" :label="__('groupstate.'.$group->status)" />
    </div>
    <div class="card-body">
        <div class="small text-body-secondary mb-2">{{ __('Trigger') }}: {{ __('trigger.'.($group->trigger ?: 'down')) }} @if($group->pool_options)· {{ $group->pool_options }}@endif</div>
        @foreach($group->members->groupBy('tier') as $tier => $members)
            <div class="d-flex align-items-center gap-2 mb-1">
                <span class="badge {{ $derived['tier'] === (int) $tier ? 'text-bg-primary' : 'text-bg-light border' }}" style="min-width:4.5rem">Tier {{ $tier }}@if($derived['tier'] === (int) $tier) <i class="fa-solid fa-star" title="{{ __('derived active tier') }}"></i>@endif</span>
                @foreach($members as $m)
                    @if($m->is_missing || ! $m->gateway)
                        <span class="badge text-bg-danger" data-bs-toggle="tooltip" title="{{ __('Member does not exist in gateway configuration') }}"><i class="fa-solid fa-circle-exclamation"></i> {{ $m->gateway_name }}</span>
                    @else
                        <a href="{{ route('gateways.show', $m->gateway) }}" class="badge text-decoration-none text-bg-{{ \App\Support\Format::stateClass($m->gateway->state) }}">{{ $m->gateway_name }}</a>
                    @endif
                @endforeach
                @if($members->count() > 1)<small class="text-body-secondary">{{ __('load balancing') }}</small>@endif
            </div>
        @endforeach
    </div>
    <div class="card-footer small text-body-secondary"><i class="fa-solid fa-circle-info"></i> {{ __('Derived') }} · <x-dt :value="$group->derived_at" /></div>
</div>
