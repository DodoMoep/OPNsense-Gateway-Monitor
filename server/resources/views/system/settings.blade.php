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
@endsection
