@extends('layouts.app')
@section('title', __('Gateway group').' '.$group->name)
@section('content')
<div class="row g-3">
    <div class="col-xl-5">
        @include('groups.card', ['group' => $group])
        <x-card :title="__('Configuration warnings')" icon="triangle-exclamation" :flush="true" class="mt-3">@include('warnings.table', ['warnings' => $warnings, 'compact' => true])</x-card>
    </div>
    <div class="col-xl-7">
        <x-card :title="__('Members')" icon="list" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>Tier</th><th>{{ __('Gateway') }}</th><th>{{ __('Status') }}</th><th>{{ __('Reported by OPNsense') }}</th><th>{{ __('Usable (derived)') }}</th></tr></thead>
                <tbody>
                @foreach($group->members as $m)
                    <tr><td>{{ $m->tier }}</td>
                        <td>@if($m->gateway)<a href="{{ route('gateways.show', $m->gateway) }}">{{ $m->gateway_name }}</a>@else{{ $m->gateway_name }} <span class="badge text-bg-danger">{{ __('missing') }}</span>@endif</td>
                        <td>@if($m->gateway)<x-state :value="$m->gateway->state" />@else–@endif</td>
                        <td>{{ $m->reported_status ?? '–' }}</td>
                        <td>@if(in_array($m->gateway_name, $derived['usable'], true))<i class="fa-solid fa-check text-success"></i>@elseif(in_array($m->gateway_name, $derived['unknown'], true))<i class="fa-solid fa-question text-secondary"></i>@else<i class="fa-solid fa-xmark text-danger"></i>@endif</td></tr>
                @endforeach
                </tbody>
            </table>
        </x-card>
        <x-card :title="__('Configuration history')" icon="clock-rotate-left" :flush="true">
            <table class="table table-sm mb-0"><thead><tr><th>{{ __('Valid from') }}</th><th>{{ __('Changes') }}</th></tr></thead>
                <tbody>@foreach($group->configurationSnapshots as $s)<tr><td><x-dt :value="$s->valid_from" /></td><td class="small"><code>{{ $s->changes ? json_encode($s->changes, JSON_UNESCAPED_SLASHES) : __('initial') }}</code></td></tr>@endforeach</tbody></table>
        </x-card>
        <p class="small text-body-secondary">{{ __('Policy-based routing traffic through this group is not confirmed by any data source.') }}</p>
    </div>
</div>
@endsection
