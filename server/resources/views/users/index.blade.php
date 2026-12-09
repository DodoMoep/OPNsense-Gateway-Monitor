@extends('layouts.app')
@section('title', __('Users'))
@section('content')
<x-card :flush="true">
    <x-slot:actions><a href="{{ route('users.create') }}" class="btn btn-sm btn-primary"><i class="fa-solid fa-plus"></i> {{ __('New user') }}</a></x-slot:actions>
    <table class="table table-sm table-hover mb-0" data-datatable>
        <thead><tr><th>{{ __('Name') }}</th><th>{{ __('E-mail') }}</th><th>{{ __('Role') }}</th><th>{{ __('Scope') }}</th><th>2FA</th><th>{{ __('Last login') }}</th><th>{{ __('Status') }}</th><th></th></tr></thead>
        <tbody>
        @foreach($users as $u)
            <tr>
                <td><a href="{{ route('users.edit', $u) }}">{{ $u->name }}</a></td><td>{{ $u->email }}</td>
                <td>{{ $u->roles->pluck('name')->map(fn ($r) => __('role.'.$r))->implode(', ') }}</td>
                <td class="small">@foreach($u->scopes as $s){{ $s->customer?->name }}@if($s->site) / {{ $s->site->name }}@endif<br>@endforeach</td>
                <td>@if($u->hasTwoFactorEnabled())<i class="fa-solid fa-check text-success"></i>@else<i class="fa-solid fa-xmark text-body-secondary"></i>@endif</td>
                <td><x-dt :value="$u->last_login_at" /></td>
                <td><x-state :value="$u->is_active ? 'active' : 'disabled'" /></td>
                <td>@if($u->id !== auth()->id())<form method="POST" action="{{ route('users.toggle', $u) }}">@csrf<button class="btn btn-sm btn-outline-secondary">{{ $u->is_active ? __('Deactivate') : __('Activate') }}</button></form>@endif</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</x-card>
@endsection
