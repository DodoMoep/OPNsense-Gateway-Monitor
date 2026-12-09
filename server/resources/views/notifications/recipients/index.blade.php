@extends('layouts.app')
@section('title', __('Recipients'))
@section('content')
@include('notifications._nav')
<div class="row g-3">
    <div class="col-xl-7">
        <x-card :title="__('Recipients')" icon="user" :flush="true">
            <table class="table table-sm table-hover mb-0" data-datatable>
                <thead><tr><th>{{ __('Name') }}</th><th>{{ __('E-mail') }}</th><th>{{ __('Customer') }}</th><th>{{ __('Language') }}</th><th>{{ __('Groups') }}</th><th></th></tr></thead>
                <tbody>
                @foreach($recipients as $r)
                    <tr class="{{ $r->is_enabled ? '' : 'text-body-secondary' }}">
                        <td>{{ $r->name }} @unless($r->is_enabled)<span class="badge text-bg-secondary">{{ __('disabled') }}</span>@endunless</td>
                        <td class="small">{{ $r->email }}</td>
                        <td class="small">{{ $r->customer?->name ?? __('global (internal)') }}@if($r->site) / {{ $r->site->name }}@endif</td>
                        <td>{{ strtoupper($r->locale) }}</td>
                        <td class="small">{{ $r->groups->pluck('name')->implode(', ') }}</td>
                        <td class="text-nowrap">@if($canManage)
                            <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#edit-r{{ $r->id }}"><i class="fa-solid fa-pen"></i></button>
                            <x-delete-button :action="route('notifications.recipients.destroy', $r)" label="" />
                        @endif</td>
                    </tr>
                    @if($canManage)
                    <tr class="collapse" id="edit-r{{ $r->id }}"><td colspan="6">
                        @include('notifications.recipients._form', ['recipient' => $r, 'action' => route('notifications.recipients.update', $r), 'method' => 'PUT'])
                    </td></tr>
                    @endif
                @endforeach
                </tbody>
            </table>
        </x-card>
        <x-card :title="__('Groups')" icon="users" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Name') }}</th><th>{{ __('Customer') }}</th><th>{{ __('Members') }}</th><th></th></tr></thead>
                <tbody>
                @forelse($groups as $g)
                    <tr>
                        <td>{{ $g->name }}@if($g->description)<div class="small text-body-secondary">{{ $g->description }}</div>@endif</td>
                        <td class="small">{{ $g->customer?->name ?? __('global (internal)') }}</td>
                        <td class="small">{{ $g->members->pluck('email')->implode(', ') }}</td>
                        <td class="text-nowrap">@if($canManage)
                            <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#edit-g{{ $g->id }}"><i class="fa-solid fa-pen"></i></button>
                            <x-delete-button :action="route('notifications.groups.destroy', $g)" label="" />
                        @endif</td>
                    </tr>
                    @if($canManage)
                    <tr class="collapse" id="edit-g{{ $g->id }}"><td colspan="4">
                        @include('notifications.recipients._group', ['group' => $g, 'action' => route('notifications.groups.update', $g), 'method' => 'PUT'])
                    </td></tr>
                    @endif
                @empty
                    <tr><td colspan="4" class="small text-body-secondary">{{ __('No groups') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-card>
    </div>
    @if($canManage)
    <div class="col-xl-5">
        <x-card :title="__('New recipient')" icon="user-plus">
            @include('notifications.recipients._form', ['recipient' => new \App\Models\NotificationRecipient(['locale' => 'de', 'is_enabled' => true]), 'action' => route('notifications.recipients.store'), 'method' => 'POST'])
        </x-card>
        <x-card :title="__('New group')" icon="users">
            @include('notifications.recipients._group', ['group' => new \App\Models\NotificationRecipientGroup, 'action' => route('notifications.groups.store'), 'method' => 'POST'])
        </x-card>
        <p class="small text-body-secondary">{{ __('Recipients do not need a user account. Global (internal) recipients can only be managed by administrators without customer restriction.') }}</p>
    </div>
    @endif
</div>
@endsection
