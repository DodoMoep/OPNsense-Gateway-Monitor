@extends('layouts.app')
@section('title', $customer->name)
@section('content')
<div class="row g-3">
    <div class="col-lg-4">
        <x-card :title="__('Customer')" icon="building">
            <x-slot:actions>
                @can('customers.manage')<a href="{{ route('customers.edit', $customer) }}" class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-pen"></i></a>@endcan
                @role('super-admin')<x-delete-button :action="route('customers.destroy', $customer)" :confirm="__('Delete customer with all sites, firewalls and history?')" />@endrole
            </x-slot:actions>
            <dl class="row mb-0">
                <dt class="col-5">{{ __('Customer number') }}</dt><dd class="col-7">{{ $customer->customer_number }}</dd>
                <dt class="col-5">{{ __('Status') }}</dt><dd class="col-7"><x-state :value="$customer->status" /></dd>
                <dt class="col-5">{{ __('Time zone') }}</dt><dd class="col-7">{{ $customer->timezone }}</dd>
                <dt class="col-5">{{ __('Contact') }}</dt><dd class="col-7">{{ $customer->contact_name }}<br>{{ $customer->contact_email }}<br>{{ $customer->contact_phone }}</dd>
                <dt class="col-5">{{ __('Notifications') }}</dt><dd class="col-7">{{ $customer->notifications_enabled ? __('enabled') : __('disabled') }}</dd>
            </dl>
            @if($customer->description)<p class="mt-2 mb-0 small">{{ $customer->description }}</p>@endif
        </x-card>
        <x-card :title="__('Logo for notifications and reports')" icon="image">
            @if($customer->logo_key)<img src="{{ url('/branding/logo/'.$customer->logo_key) }}" alt="{{ $customer->name }}" style="max-height: 48px" class="mb-2 d-block">@endif
            @can('customers.manage')
                <form method="POST" action="{{ route('customers.logo', $customer) }}" enctype="multipart/form-data" class="d-flex gap-2 flex-wrap">
                    @csrf
                    <input type="file" name="logo" accept="image/png,image/jpeg" class="form-control form-control-sm" style="max-width: 16rem">
                    <button class="btn btn-sm btn-primary">{{ __('Upload') }}</button>
                    @if($customer->logo_key)<button class="btn btn-sm btn-outline-danger" name="remove" value="1">{{ __('Remove') }}</button>@endif
                </form>
                @error('logo')<div class="text-danger small">{{ $message }}</div>@enderror
                <div class="form-text">{{ __('PNG or JPEG, max. 512 KB.') }}</div>
            @endcan
        </x-card>
    </div>
    <div class="col-lg-8">
        <x-card :title="__('Sites')" icon="location-dot" :flush="true">
            <x-slot:actions>@can('sites.manage')<a class="btn btn-sm btn-primary" href="{{ route('sites.create', ['customer' => $customer->id]) }}"><i class="fa-solid fa-plus"></i> {{ __('New site') }}</a>@endcan</x-slot:actions>
            <table class="table table-sm mb-0">
                <thead><tr><th>{{ __('Code') }}</th><th>{{ __('Name') }}</th><th>{{ __('Status') }}</th><th class="text-end">{{ __('Firewalls') }}</th></tr></thead>
                <tbody>@foreach($customer->sites as $site)<tr><td>{{ $site->code }}</td><td><a href="{{ route('sites.show', $site) }}">{{ $site->name }}</a></td><td><x-state :value="$site->status" /></td><td class="text-end">{{ $site->firewalls_count }}</td></tr>@endforeach</tbody>
            </table>
        </x-card>
        <x-card :title="__('Firewalls')" icon="shield-halved" :flush="true">
            @include('firewalls.table', ['firewalls' => $firewalls])
        </x-card>
    </div>
</div>
@endsection
