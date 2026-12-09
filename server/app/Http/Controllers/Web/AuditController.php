<?php

namespace App\Http\Controllers\Web;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AuditController extends WebController
{
    public function index(Request $request): View
    {
        $this->requirePermission($request, 'audit.view');
        $user = $this->user($request);
        $logs = AuditLog::query()
            ->when(! $user->tenantScope()->unrestricted, fn ($q) => $q->whereIn('customer_id', $user->tenantScope()->customerIds ?: [0]))
            ->with('user')->orderByDesc('id')->limit(2000)->get();

        return view('system.audit', compact('logs'));
    }
}
