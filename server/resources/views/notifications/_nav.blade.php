@php
    $tabs = [
        ['notifications.index', 'gauge', __('Overview'), 'notifications.view', 'notifications.index'],
        ['notifications.rules.index', 'list-check', __('Rules'), 'notifications.view', 'notifications.rules.*'],
        ['notifications.recipients.index', 'address-book', __('Recipients'), 'recipients.view', 'notifications.recipients.*'],
        ['notifications.profiles.index', 'paper-plane', __('Sending profiles'), 'mail-profiles.view', 'notifications.profiles.*'],
        ['notifications.templates.index', 'file-code', __('Templates'), 'notification-templates.view', 'notifications.templates.*'],
        ['notifications.reports.index', 'file-lines', __('Reports'), 'reports.view', 'notifications.reports.*'],
        ['notifications.deliveries.index', 'clock-rotate-left', __('Delivery log'), 'notification-logs.view', 'notifications.deliveries.*'],
    ];
@endphp
<ul class="nav nav-tabs mb-3 flex-nowrap overflow-auto">
    @foreach($tabs as [$route, $icon, $label, $permission, $pattern])
        @can($permission)
            <li class="nav-item"><a class="nav-link text-nowrap {{ request()->routeIs($pattern) ? 'active' : '' }}" href="{{ route($route) }}"><i class="fa-solid fa-{{ $icon }} me-1"></i>{{ $label }}</a></li>
        @endcan
    @endforeach
</ul>
@if(session('test_result'))
    @php($r = session('test_result'))
    <div class="alert {{ $r['ok'] ? 'alert-success' : 'alert-danger' }}">
        <div class="fw-semibold mb-1">
            {{ __('Test result') }}: {{ $r['profile'] }} ({{ $r['method'] }}) –
            {{ $r['ok'] ? __('accepted by the server (delivery to the mailbox is not confirmed)') : __('failed') }}
            @if(!empty($r['status'])) · {{ __('Status') }}: {{ __('delivery.'.$r['status']) }}@endif
        </div>
        @if(!empty($r['error']))<div class="small">{{ $r['error'] }}</div>@endif
        @if(!empty($r['diagnostics']))
            <table class="table table-sm small mb-0 mt-2"><tbody>
            @foreach($r['diagnostics'] as $k => $v)
                @if($v !== null && $v !== '')<tr><th class="w-25">{{ $k }}</th><td class="text-break">{{ is_scalar($v) ? (is_bool($v) ? ($v ? 'true' : 'false') : $v) : json_encode($v) }}</td></tr>@endif
            @endforeach
            </tbody></table>
        @endif
        @if(!empty($r['delivery_id']))<a class="small" href="{{ route('notifications.deliveries.show', $r['delivery_id']) }}">{{ __('Open in delivery log') }}</a>@endif
    </div>
@endif
