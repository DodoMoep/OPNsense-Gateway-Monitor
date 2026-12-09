@extends('layouts.app')
@section('title', __('Templates'))
@section('content')
@include('notifications._nav')
<div class="row g-3">
    <div class="col-xl-7">
        <x-card :title="__('Adjusted templates')" icon="file-code" :flush="true">
            <table class="table table-sm table-hover mb-0">
                <thead><tr><th>{{ __('Message') }}</th><th>{{ __('Language') }}</th><th>{{ __('Set') }}</th><th>{{ __('Customer') }}</th><th>{{ __('Version') }}</th><th>{{ __('Status') }}</th><th></th></tr></thead>
                <tbody>
                @forelse($templates as $t)
                    <tr class="{{ $t->is_active ? '' : 'text-body-secondary' }}">
                        <td>{{ __('template.'.$t->template_key) }}</td>
                        <td>{{ strtoupper($t->locale) }}</td>
                        <td><code>{{ $t->set_name }}</code></td>
                        <td class="small">{{ $t->customer?->name ?? __('global') }}</td>
                        <td>v{{ $t->version }}</td>
                        <td>{{ $t->is_active ? __('active') : __('inactive (default used)') }}</td>
                        <td class="text-nowrap">
                            <a class="btn btn-sm btn-outline-secondary" href="{{ route('notifications.templates.edit', ['template' => $t->id]) }}"><i class="fa-solid fa-pen"></i></a>
                            @if($canManage)
                                @if($t->is_active)
                                    <form method="POST" action="{{ route('notifications.templates.reset', $t) }}" class="d-inline" data-confirm="{{ __('Use the default template again?') }}">@csrf<button class="btn btn-sm btn-outline-warning" title="{{ __('Reset to default') }}"><i class="fa-solid fa-rotate-left"></i></button></form>
                                @else
                                    <form method="POST" action="{{ route('notifications.templates.activate', $t) }}" class="d-inline">@csrf<button class="btn btn-sm btn-outline-success" title="{{ __('Activate') }}"><i class="fa-solid fa-check"></i></button></form>
                                @endif
                                <x-delete-button :action="route('notifications.templates.destroy', $t)" label="" />
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="small text-body-secondary">{{ __('No adjusted templates – the built-in default templates are used.') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-card>
    </div>
    <div class="col-xl-5">
        <x-card :title="__('Edit template')" icon="pen-to-square">
            <form method="GET" action="{{ route('notifications.templates.edit') }}" class="row g-2">
                <div class="col-md-6"><label class="form-label small">{{ __('Message') }}</label>
                    <select name="key" class="form-select form-select-sm">@foreach($keys as $k)<option value="{{ $k }}">{{ __('template.'.$k) }}</option>@endforeach</select></div>
                <div class="col-md-6"><label class="form-label small">{{ __('Language') }}</label>
                    <select name="locale" class="form-select form-select-sm">@foreach($locales as $l)<option value="{{ $l }}">{{ strtoupper($l) }}</option>@endforeach</select></div>
                <div class="col-md-6"><label class="form-label small">{{ __('Customer') }}</label>
                    <select name="customer_id" class="form-select form-select-sm">
                        @if($unrestricted)<option value="">{{ __('global') }}</option>@endif
                        @foreach($customers as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach
                    </select></div>
                <div class="col-md-6"><label class="form-label small">{{ __('Template set') }}</label>
                    <input name="set_name" class="form-control form-control-sm" value="default" pattern="[A-Za-z0-9_\-]+"></div>
                <div class="col-12"><button class="btn btn-sm btn-primary">{{ __('Open editor') }}</button></div>
            </form>
        </x-card>
        <x-card :title="__('How templates are chosen')" icon="circle-info">
            <p class="small">{{ __('For each message the system uses the first active template found: customer + set of the rule → global + set → customer + "default" → global + "default" → built-in default. Templates support German and English.') }}</p>
            <p class="small mb-0">{{ __('The template language only allows placeholders, conditions and lists. PHP, Blade or shell commands are not executed; active HTML content (scripts, event handlers) is removed.') }}</p>
        </x-card>
    </div>
</div>
@endsection
