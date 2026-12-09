@extends('layouts.app')
@section('title', __('Customers'))
@section('content')
<x-card :flush="true">
    <x-slot:actions>@role('super-admin')<a href="{{ route('customers.create') }}" class="btn btn-sm btn-primary"><i class="fa-solid fa-plus"></i> {{ __('New customer') }}</a>@endrole</x-slot:actions>
    <table class="table table-hover mb-0" data-datatable>
        <thead><tr><th>{{ __('Customer number') }}</th><th>{{ __('Name') }}</th><th>{{ __('Contact') }}</th><th>{{ __('Status') }}</th><th class="text-end">{{ __('Sites') }}</th><th class="text-end">{{ __('Firewalls') }}</th><th class="text-end">{{ __('Collectors') }}</th></tr></thead>
        <tbody>
        @foreach($customers as $customer)
            <tr>
                <td>{{ $customer->customer_number }}</td>
                <td><a href="{{ route('customers.show', $customer) }}">{{ $customer->name }}</a></td>
                <td>{{ $customer->contact_name }} @if($customer->contact_email)<br><small>{{ $customer->contact_email }}</small>@endif</td>
                <td><x-state :value="$customer->status" /></td>
                <td class="text-end">{{ $customer->sites_count }}</td>
                <td class="text-end">{{ $customer->firewalls_count }}</td>
                <td class="text-end">{{ $customer->collectors_count }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</x-card>
@endsection
