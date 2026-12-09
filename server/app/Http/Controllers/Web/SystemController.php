<?php

namespace App\Http\Controllers\Web;

use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\HealthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SystemController extends WebController
{
    /** Settings editable in the UI (stored in the settings table, applied at boot). */
    public const EDITABLE = [
        'ogm.retention.measurements_days' => ['integer', 'min:7', 'max:3650'],
        'ogm.retention.hourly_months' => ['integer', 'min:1', 'max:120'],
        'ogm.retention.daily_years' => ['integer', 'min:1', 'max:50'],
        'ogm.retention.raw_logs_days' => ['integer', 'min:7', 'max:3650'],
        'ogm.retention.heartbeats_days' => ['integer', 'min:1', 'max:365'],
        'ogm.state.historical_threshold_seconds' => ['integer', 'min:60', 'max:86400'],
        'ogm.state.failover_correlation_seconds' => ['integer', 'min:10', 'max:3600'],
        'ogm.statistics.sla_exclude_maintenance' => ['boolean'],
        'ogm.logs.initial_lookback_days' => ['integer', 'min:1', 'max:365'],
        'ogm.notifications.correlation_window_seconds' => ['integer', 'min:0', 'max:3600'],
        'ogm.notifications.offline_review_quiet_seconds' => ['integer', 'min:60', 'max:7200'],
        'ogm.notifications.offline_review_max_wait_seconds' => ['integer', 'min:300', 'max:86400'],
        'ogm.notifications.store_bodies' => ['boolean'],
        'ogm.notifications.body_retention_days' => ['integer', 'min:1', 'max:3650'],
        'ogm.notifications.delivery_retention_days' => ['integer', 'min:7', 'max:3650'],
        'ogm.notifications.max_attempts' => ['integer', 'min:1', 'max:20'],
        'ogm.reports.file_retention_days' => ['integer', 'min:1', 'max:365'],
    ];

    public function settings(Request $request): View
    {
        $this->requirePermission($request, 'settings.manage');
        $values = [];
        foreach (array_keys(self::EDITABLE) as $key) {
            $values[$key] = config($key);
        }

        return view('system.settings', ['values' => $values, 'intervals' => config('ogm.intervals')]);
    }

    public function updateSettings(Request $request, AuditLogger $audit): RedirectResponse
    {
        $this->requirePermission($request, 'settings.manage');
        $rules = [];
        foreach (self::EDITABLE as $key => $rule) {
            $rules[str_replace('.', '__', $key)] = array_merge(['nullable'], $rule);
        }
        $data = $request->validate($rules);
        foreach (self::EDITABLE as $key => $rule) {
            $field = str_replace('.', '__', $key);
            $value = in_array('boolean', $rule, true) ? $request->boolean($field) : ($data[$field] ?? null);
            if ($value !== null) {
                Setting::write($key, $value);
            }
        }
        $audit->log('settings.updated', null, $data);

        return back()->with('status', __('ui.saved'));
    }

    public function status(Request $request, HealthService $health): View
    {
        $this->requirePermission($request, 'system.view');

        return view('system.status', ['diagnostics' => $health->diagnostics()]);
    }
}
