<?php

namespace App\Http\Controllers\Web;

use App\Models\NotificationDelivery;
use App\Models\NotificationIncident;
use App\Models\ReportSchedule;
use App\Models\TransportProfile;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Notification overview and correlated incidents.
 */
class NotificationController extends WebController
{
    public function index(Request $request): View
    {
        $this->requirePermission($request, 'notifications.view');
        $user = $this->user($request);
        $since = now()->subDay();

        return view('notifications.index', [
            'openIncidents' => NotificationIncident::query()->visibleTo($user)->where('status', 'open')
                ->with(['customer', 'site', 'firewall', 'collector'])->orderByDesc('opened_at')->limit(50)->get(),
            'recentIncidents' => NotificationIncident::query()->visibleTo($user)->where('status', 'resolved')
                ->with(['customer', 'site', 'firewall', 'collector'])->orderByDesc('opened_at')->limit(30)->get(),
            'statusCounts' => NotificationDelivery::query()->visibleTo($user)->where('created_at', '>=', $since)
                ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status'),
            'problemProfiles' => TransportProfile::query()->visibleTo($user)->whereNotNull('last_error_at')
                ->where(fn ($q) => $q->whereNull('last_success_at')->orWhereColumn('last_error_at', '>', 'last_success_at'))->get(),
            'nextReports' => ReportSchedule::query()->visibleTo($user)->where('is_enabled', true)->whereNotNull('next_run_at')
                ->orderBy('next_run_at')->limit(5)->get(),
            'hasDefaultProfile' => TransportProfile::defaultFor(null) !== null,
        ]);
    }

    public function incident(Request $request, string $uuid): View
    {
        $this->requirePermission($request, 'notifications.view');
        $incident = NotificationIncident::query()->visibleTo($this->user($request))->where('uuid', $uuid)
            ->with(['customer', 'site', 'firewall', 'collector', 'failoverEpisode'])->firstOrFail();

        return view('notifications.incident', [
            'incident' => $incident,
            'events' => $incident->events()->with(['gateway', 'firewall'])->get(),
            'deliveries' => $incident->deliveries()->with(['rule', 'profile'])->orderBy('id')->get(),
            'canViewLog' => $this->user($request)->can('notification-logs.view'),
        ]);
    }
}
