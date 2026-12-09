@extends('layouts.app')
@section('title', __('Message').' #'.$delivery->id)
@section('content')
@include('notifications._nav')
<div class="row g-3">
    <div class="col-xl-5">
        <x-card :title="__('Message').' #'.$delivery->id" icon="envelope">
            <x-slot:actions>@if($canResend)
                <form method="POST" action="{{ route('notifications.deliveries.resend', $delivery) }}" data-confirm="{{ $delivery->status === 'delivery_unknown' ? __('The message may already have been delivered. Send it again anyway?') : __('Send this message again?') }}">@csrf<button class="btn btn-sm btn-outline-primary"><i class="fa-solid fa-rotate"></i> {{ __('Resend') }}</button></form>
            @endif</x-slot:actions>
            @error('resend')<div class="alert alert-danger small">{{ $message }}</div>@enderror
            <dl class="row small mb-0">
                <dt class="col-5">{{ __('Status') }}</dt><dd class="col-7"><x-state :value="$delivery->status" :label="__('delivery.'.$delivery->status)" />@if($delivery->is_test) <span class="badge text-bg-warning">{{ __('test') }}</span>@endif</dd>
                @if($delivery->suppression_reason)<dt class="col-5">{{ __('Reason') }}</dt><dd class="col-7">{{ __('reason.'.$delivery->suppression_reason) }}</dd>@endif
                <dt class="col-5">{{ __('Message') }}</dt><dd class="col-7">{{ __('kind.'.$delivery->kind) }}</dd>
                <dt class="col-5">{{ __('Subject') }}</dt><dd class="col-7">{{ $delivery->subject ?? '–' }}</dd>
                <dt class="col-5">{{ __('Customer') }}</dt><dd class="col-7">{{ $delivery->customer?->name ?? __('System') }}@if($delivery->site) / {{ $delivery->site->name }}@endif @if($delivery->firewall) / {{ $delivery->firewall->name }}@endif</dd>
                @if($delivery->incident)<dt class="col-5">{{ __('Incident') }}</dt><dd class="col-7"><a href="{{ route('notifications.incidents.show', $delivery->incident->uuid) }}">{{ \Illuminate\Support\Str::limit($delivery->incident->title, 60) }}</a></dd>@endif
                @if($delivery->reportRun)<dt class="col-5">{{ __('Report') }}</dt><dd class="col-7">{{ $delivery->reportRun->schedule?->name }}</dd>@endif
                <dt class="col-5">{{ __('Rule') }}</dt><dd class="col-7">{{ $delivery->rule?->name ?? '–' }}</dd>
                <dt class="col-5">{{ __('Profile') }}</dt><dd class="col-7">{{ $delivery->profile?->name ?? '–' }} ({{ $delivery->method ?? '–' }})</dd>
                @foreach(['to' => 'To', 'cc' => 'CC', 'bcc' => 'BCC'] as $field => $label)
                    @if(!empty($delivery->recipients[$field]))<dt class="col-5">{{ $label }}</dt><dd class="col-7 text-break">{{ implode(', ', $delivery->recipients[$field]) }}</dd>@endif
                @endforeach
                <dt class="col-5">{{ __('Language') }}</dt><dd class="col-7">{{ strtoupper((string) $delivery->locale) }}</dd>
                <dt class="col-5">{{ __('Created') }}</dt><dd class="col-7"><x-dt :value="$delivery->created_at" /></dd>
                <dt class="col-5">{{ __('Scheduled for') }}</dt><dd class="col-7"><x-dt :value="$delivery->scheduled_for" /></dd>
                <dt class="col-5">{{ __('Accepted at') }}</dt><dd class="col-7"><x-dt :value="$delivery->sent_at" /></dd>
                @if($delivery->next_attempt_at)<dt class="col-5">{{ __('Next attempt') }}</dt><dd class="col-7"><x-dt :value="$delivery->next_attempt_at" /></dd>@endif
                <dt class="col-5">{{ __('Attempts') }}</dt><dd class="col-7">{{ $delivery->attempts }}</dd>
                @if($delivery->http_status)<dt class="col-5">HTTP</dt><dd class="col-7">{{ $delivery->http_status }}</dd>@endif
                @if($delivery->message_id)<dt class="col-5">{{ __('Message ID') }}</dt><dd class="col-7 text-break"><code>{{ $delivery->message_id }}</code></dd>@endif
                @if($delivery->external_request_id)<dt class="col-5">{{ __('Request ID') }}</dt><dd class="col-7 text-break"><code>{{ $delivery->external_request_id }}</code></dd>@endif
                @if($delivery->error)<dt class="col-5">{{ __('Error') }}</dt><dd class="col-7 text-danger text-break">{{ $delivery->error }}</dd>@endif
            </dl>
            @if(!empty($delivery->resolution))
                <hr><div class="small"><strong>{{ __('Rule resolution') }}</strong>
                    <pre class="ogm-code small mb-0">{{ json_encode($delivery->resolution, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre></div>
            @endif
        </x-card>
    </div>
    <div class="col-xl-7">
        <x-card :title="__('Attempts')" icon="list-ol" :flush="true">
            <table class="table table-sm mb-0">
                <thead><tr><th>#</th><th>{{ __('Start') }}</th><th>{{ __('Profile') }}</th><th>{{ __('Outcome') }}</th><th>{{ __('Duration') }}</th><th>{{ __('Details') }}</th></tr></thead>
                <tbody>
                @forelse($delivery->attemptHistory as $a)
                    <tr>
                        <td>{{ $a->attempt }}</td>
                        <td class="small text-nowrap"><x-dt :value="$a->started_at" /></td>
                        <td class="small">{{ $a->profile?->name ?? '–' }} <span class="text-body-secondary">{{ $a->method }}</span></td>
                        <td><x-state :value="['accepted' => 'accepted', 'failed' => 'failed', 'retry' => 'retry_scheduled', 'unknown' => 'delivery_unknown'][$a->outcome] ?? $a->outcome" :label="__('outcome.'.$a->outcome)" /></td>
                        <td class="small">{{ $a->duration_ms !== null ? $a->duration_ms.' ms' : '–' }}</td>
                        <td class="small text-break">
                            @if($a->http_status)HTTP {{ $a->http_status }}<br>@endif
                            @if($a->error)<span class="text-danger">{{ $a->error }}</span><br>@endif
                            @if($a->external_request_id)request-id <code>{{ $a->external_request_id }}</code><br>@endif
                            @if(!empty($a->diagnostics))<code>{{ json_encode($a->diagnostics, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</code>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="small text-body-secondary">{{ __('No send attempt yet') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </x-card>
        @if($delivery->body_html !== null || $delivery->body_text !== null)
            <x-card :title="__('Stored content')" icon="eye">
                @if($delivery->body_html !== null)<iframe src="{{ route('notifications.deliveries.body', $delivery) }}" sandbox class="w-100 border rounded bg-white" style="height: 480px" title="content"></iframe>@endif
                @if($delivery->body_text !== null)<pre class="ogm-code small mt-2" style="max-height: 300px">{{ $delivery->body_text }}</pre>@endif
                <div class="small text-body-secondary">{{ __('Stored until :date', ['date' => \App\Support\Format::dt($delivery->body_expires_at)]) }}</div>
            </x-card>
        @else
            <p class="small text-body-secondary">{{ __('The message content is not stored (can be enabled in the settings with a retention period).') }}</p>
        @endif
    </div>
</div>
@endsection
