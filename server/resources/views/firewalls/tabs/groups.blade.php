<div class="row g-3">
    @forelse($groups as $group)<div class="col-lg-6 col-xxl-4">@include('groups.card', ['group' => $group])</div>
    @empty<p class="text-body-secondary">{{ __('No gateway groups configured or capability not available.') }}</p>@endforelse
</div>
<p class="small text-body-secondary">{{ __('The active tier is derived from gateway states and the group trigger. It is not reported by OPNsense and does not prove where traffic flows.') }}</p>
