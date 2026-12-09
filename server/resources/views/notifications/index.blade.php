@extends('layouts.app')
@section('title', __('Notifications'))
@section('content')
@include('notifications._nav')
@if(!$hasDefaultProfile)
    <div class="alert alert-warning">{{ __('No enabled global default sending profile. E-mails without a rule or customer profile cannot be sent.') }} @can('mail-profiles.manage')<a href="{{ route('notifications.profiles.index') }}">{{ __('Sending profiles') }}</a>@endcan</div>
@endif
@foreach($problemProfiles as $p)
    <div class="alert alert-danger py-2 small"><i class="fa-solid fa-triangle-exclamation me-1"></i>{{ __('Sending profile :name: last error :at', ['name' => $p->name, 'at' => \App\Support\Format::dt($p->last_error_at)]) }} – {{ \Illuminate\Support\Str::limit($p->last_error, 200) }}</div>
@endforeach
<div class="row row-cols-2 row-cols-md-5 g-3 mb-3">
    @foreach(['accepted' => ['success', 'check'], 'failed' => ['danger', 'xmark'], 'delivery_unknown' => ['warning', 'question'], 'retry_scheduled' => ['info', 'rotate'], 'suppressed' => ['secondary', 'volume-xmark']] as $status => [$variant, $icon])
        <x-kpi :label="__('delivery.'.$status).' (24 h)'" :value="(string) ($statusCounts[$status] ?? 0)" :variant="$variant" :icon="$icon"
            :href="route('notifications.deliveries.index', ['status' => $status])" />
    @endforeach
</div>
<div class="row g-3">
    <div class="col-xl-8">
        <x-card :title="__('Open incidents')" icon="bolt" :flush="true">
            @include('notifications._incidents', ['incidents' => $openIncidents, 'empty' => __('No open incidents')])
        </x-card>
        <x-card :title="__('Recently resolved')" icon="check" :flush="true">
            @include('notifications._incidents', ['incidents' => $recentIncidents, 'empty' => __('No resolved incidents')])
        </x-card>
    </div>
    <div class="col-xl-4">
        <x-card :title="__('Next reports')" icon="file-lines" :flush="true">
            <ul class="list-group list-group-flush">
                @forelse($nextReports as $s)
                    <li class="list-group-item small d-flex justify-content-between"><span>{{ $s->name }}</span><x-dt :value="$s->next_run_at" /></li>
                @empty
                    <li class="list-group-item small text-body-secondary">{{ __('No scheduled reports') }}</li>
                @endforelse
            </ul>
        </x-card>
        <x-card :title="__('How it works')" icon="circle-info">
            <p class="small mb-2">{{ __('Related events of a firewall or collector are combined into one incident within the correlation window. Every address receives each message of an incident only once, even if several rules match (the most specific rule wins).') }}</p>
            <p class="small mb-0">{{ __('"Accepted" means the mail server or Microsoft 365 accepted the message. Delivery to the mailbox is not confirmed. Messages whose state is unclear after a connection loss are not resent automatically.') }}</p>
        </x-card>
    </div>
</div>
@endsection
