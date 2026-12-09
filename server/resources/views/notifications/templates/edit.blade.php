@extends('layouts.app')
@section('title', __('Template').': '.__('template.'.$key).' ('.strtoupper($locale).')')
@section('content')
@include('notifications._nav')
<div class="row g-3">
    <div class="col-xl-6">
        <form method="POST" action="{{ route('notifications.templates.save') }}" data-template-preview="{{ route('notifications.templates.preview') }}" id="template-form">
            @csrf
            @if($template)<input type="hidden" name="template" value="{{ $template->id }}">@endif
            <input type="hidden" name="key" value="{{ $key }}">
            <input type="hidden" name="locale" value="{{ $locale }}">
            <input type="hidden" name="set_name" value="{{ $set }}">
            <input type="hidden" name="customer_id" value="{{ $customerId }}">
            <x-card :title="__('Content')" icon="file-code">
                <p class="small text-body-secondary mb-2">
                    {{ __('Customer') }}: {{ $customerId ? optional($customers->firstWhere('id', $customerId))->name : __('global') }} ·
                    {{ __('Set') }}: <code>{{ $set }}</code> ·
                    {{ $template ? __('Version :v', ['v' => $template->version]).($template->is_active ? '' : ' ('.__('inactive').')') : __('new adjustment (prefilled with the effective template)') }}
                </p>
                <label class="form-label">{{ __('Subject') }}</label>
                <input name="subject" class="form-control font-monospace mb-2 @error('subject') is-invalid @enderror" value="{{ old('subject', $content['subject']) }}" @unless($canManage) readonly @endunless>
                @error('subject')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <label class="form-label">HTML</label>
                <textarea name="body_html" class="form-control font-monospace small mb-2 @error('body_html') is-invalid @enderror" rows="16" spellcheck="false" @unless($canManage) readonly @endunless>{{ old('body_html', $content['html']) }}</textarea>
                @error('body_html')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <label class="form-label">{{ __('Plain text') }}</label>
                <textarea name="body_text" class="form-control font-monospace small @error('body_text') is-invalid @enderror" rows="10" spellcheck="false" @unless($canManage) readonly @endunless>{{ old('body_text', $content['text']) }}</textarea>
                @error('body_text')<div class="invalid-feedback">{{ $message }}</div>@enderror
                @if($canManage)
                    <div class="d-flex gap-2 mt-3">
                        <button class="btn btn-primary">{{ __('Save as new version') }}</button>
                        <a class="btn btn-outline-secondary" href="{{ route('notifications.templates.index') }}">{{ __('Back') }}</a>
                    </div>
                @endif
            </x-card>
        </form>
        @if($canTest)
        <x-card :title="__('Send test message')" icon="vial">
            <form method="POST" action="{{ route('notifications.templates.test') }}" class="row g-2 align-items-end" data-copy-template>
                @csrf
                <input type="hidden" name="key" value="{{ $key }}"><input type="hidden" name="locale" value="{{ $locale }}">
                <input type="hidden" name="set_name" value="{{ $set }}"><input type="hidden" name="customer_id" value="{{ $customerId }}">
                <input type="hidden" name="subject"><input type="hidden" name="body_html"><input type="hidden" name="body_text">
                <div class="col-md-5"><label class="form-label small">{{ __('Sending profile') }}</label>
                    <select name="profile_id" class="form-select form-select-sm">@foreach($profiles as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select></div>
                <div class="col-md-5"><label class="form-label small">{{ __('Test recipient') }}</label>
                    <input type="email" name="address" class="form-control form-control-sm" value="{{ old('address', auth()->user()->email) }}"></div>
                <div class="col-md-2"><button class="btn btn-sm btn-outline-primary w-100" title="{{ __('Send test message') }}"><i class="fa-solid fa-paper-plane"></i></button></div>
                @error('address')<div class="col-12 text-danger small">{{ $message }}</div>@enderror
                <div class="col-12 form-text">{{ __('The test uses synthetic example data and is marked as test.') }}</div>
            </form>
        </x-card>
        @endif
        @if($template && $canManage)
        <x-card :title="__('Duplicate')" icon="copy">
            <form method="POST" action="{{ route('notifications.templates.duplicate', $template) }}" class="row g-2 align-items-end">
                @csrf
                <div class="col-md-4"><label class="form-label small">{{ __('Customer') }}</label>
                    <select name="customer_id" class="form-select form-select-sm">@if($unrestricted)<option value="">{{ __('global') }}</option>@endif @foreach($customers as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select></div>
                <div class="col-md-3"><label class="form-label small">{{ __('Set') }}</label><input name="set_name" class="form-control form-control-sm" value="{{ $set }}"></div>
                <div class="col-md-2"><label class="form-label small">{{ __('Language') }}</label>
                    <select name="locale" class="form-select form-select-sm"><option value="de" @selected($locale === 'de')>DE</option><option value="en" @selected($locale === 'en')>EN</option></select></div>
                <div class="col-md-3"><button class="btn btn-sm btn-outline-secondary w-100">{{ __('Duplicate') }}</button></div>
                @error('set_name')<div class="col-12 text-danger small">{{ $message }}</div>@enderror
            </form>
        </x-card>
        <x-card :title="__('Versions')" icon="clock-rotate-left" :flush="true">
            <table class="table table-sm mb-0">
                @foreach($versions as $version)
                    <tr><td>v{{ $version->version }}</td><td><x-dt :value="$version->created_at" /></td><td class="small">{{ $version->author?->name }}</td>
                        <td class="text-end">@if($version->version !== $template->version)<form method="POST" action="{{ route('notifications.templates.restore', [$template, $version]) }}" class="d-inline">@csrf<button class="btn btn-sm btn-outline-secondary">{{ __('Restore') }}</button></form>@endif</td></tr>
                @endforeach
            </table>
        </x-card>
        @endif
    </div>
    <div class="col-xl-6">
        <x-card :title="__('Preview (example data)')" icon="eye">
            <div id="template-preview-errors" class="alert alert-warning small py-1 d-none"></div>
            <div class="small text-body-secondary">{{ __('Subject') }}</div>
            <div id="template-preview-subject" class="fw-semibold mb-2"></div>
            <iframe id="template-preview-frame" sandbox title="preview" class="w-100 border rounded bg-white" style="height: 560px"></iframe>
            <div class="small text-body-secondary mt-2">{{ __('Plain text') }}</div>
            <pre id="template-preview-text" class="ogm-code small" style="max-height: 300px"></pre>
        </x-card>
        <x-card :title="__('Placeholders')" icon="code" :flush="true">
            @php($o = '{'.'{')
            @php($c = '}'.'}')
            <table class="table table-sm small mb-0">
                @foreach($placeholders as $name => $description)<tr><td><code>{{ $o.$name.$c }}</code></td><td>{{ $description }}</td></tr>@endforeach
                <tr><td colspan="2" class="text-body-secondary">{{ __('Conditions') }}: <code>{{ $o.'#if failover.detected'.$c }} … {{ $o.'else'.$c }} … {{ $o.'/if'.$c }}</code> · {{ __('Lists') }}: <code>{{ $o.'#each events'.$c }} … {{ $o.'/each'.$c }}</code></td></tr>
            </table>
        </x-card>
    </div>
</div>
@endsection
