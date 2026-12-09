@extends('layouts.app')
@section('title', __('Settings'))
@section('content')
<form method="POST" action="{{ route('settings.update') }}">
    @csrf @method('PUT')
    <div class="row g-3">
        <div class="col-xl-6">
            <x-card :title="__('Retention and analysis')" icon="database">
                <div class="row">
                    @foreach($values as $key => $value)
                        @if(is_bool($value))
                            <x-check :name="str_replace('.', '__', $key)" :label="__('setting.'.str_replace('.', '_', $key))" :checked="$value" />
                        @else
                            <x-field :name="str_replace('.', '__', $key)" :label="__('setting.'.str_replace('.', '_', $key))" type="number" :value="$value" />
                        @endif
                    @endforeach
                </div>
                <button class="btn btn-primary">{{ __('Save') }}</button>
            </x-card>
        </div>
        <div class="col-xl-6">
            <x-card :title="__('Default intervals (seconds)')" icon="clock">
                <table class="table table-sm mb-0"><tbody>@foreach($intervals as $k => $v)<tr><td>{{ __('capability.'.$k) }}</td><td class="text-end">{{ $v }}</td></tr>@endforeach</tbody></table>
                <p class="small text-body-secondary mt-2 mb-0">{{ __('Defaults are set via environment variables (OGM_INTERVAL_*). Per-firewall overrides are configured on the firewall.') }}</p>
            </x-card>
        </div>
    </div>
</form>
<div class="row g-3">
    <div class="col-xl-6">
        <x-card :title="__('Branding of notifications and reports')" icon="image">
            <form method="POST" action="{{ route('settings.logo') }}" enctype="multipart/form-data" class="row g-2 align-items-end mb-3">
                @csrf
                <div class="col-md-8"><label class="form-label">{{ __('Application logo (PNG/JPEG, max. 512 KB)') }}</label><input type="file" name="logo" accept="image/png,image/jpeg" class="form-control form-control-sm"></div>
                <div class="col-md-4 d-flex gap-2"><button class="btn btn-sm btn-primary">{{ __('Upload') }}</button>
                    @if(\App\Models\Setting::read('ogm.branding.app_logo_key'))<button class="btn btn-sm btn-outline-danger" name="remove" value="1">{{ __('Remove') }}</button>@endif</div>
                @error('logo')<div class="col-12 text-danger small">{{ $message }}</div>@enderror
            </form>
            @if(\App\Models\Setting::read('ogm.branding.app_logo_key'))<img src="{{ url('/branding/logo/app-'.\App\Models\Setting::read('ogm.branding.app_logo_key')) }}" alt="logo" style="max-height: 40px" class="mb-3">@endif
            <form method="POST" action="{{ route('settings.logo') }}" class="row g-2">
                @csrf
                <div class="col-12"><label class="form-label">{{ __('Footer of notification e-mails') }}</label><textarea name="footer" class="form-control form-control-sm" rows="2" maxlength="500">{{ \App\Models\Setting::read('ogm.notifications.footer') }}</textarea></div>
                <div class="col-12"><button class="btn btn-sm btn-primary">{{ __('Save') }}</button></div>
            </form>
        </x-card>
    </div>
</div>
@endsection
