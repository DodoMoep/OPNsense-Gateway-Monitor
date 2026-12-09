<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Web\AuditController;
use App\Http\Controllers\Web\BrandingController;
use App\Http\Controllers\Web\CollectorController;
use App\Http\Controllers\Web\CustomerController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\EventController;
use App\Http\Controllers\Web\FailoverController;
use App\Http\Controllers\Web\FirewallController;
use App\Http\Controllers\Web\GatewayController;
use App\Http\Controllers\Web\GroupController;
use App\Http\Controllers\Web\HealthController;
use App\Http\Controllers\Web\MaintenanceController;
use App\Http\Controllers\Web\NotificationController;
use App\Http\Controllers\Web\Notifications\DeliveryLogController;
use App\Http\Controllers\Web\Notifications\NotificationRuleController;
use App\Http\Controllers\Web\Notifications\NotificationTemplateController;
use App\Http\Controllers\Web\Notifications\RecipientController;
use App\Http\Controllers\Web\Notifications\ReportScheduleController;
use App\Http\Controllers\Web\Notifications\TransportProfileController;
use App\Http\Controllers\Web\OutageController;
use App\Http\Controllers\Web\ProfileController;
use App\Http\Controllers\Web\SiteController;
use App\Http\Controllers\Web\StatisticsController;
use App\Http\Controllers\Web\SystemController;
use App\Http\Controllers\Web\UserController;
use App\Http\Controllers\Web\WarningController;
use Illuminate\Support\Facades\Route;

// Public health endpoints (no details).
Route::get('/health/live', [HealthController::class, 'live'])->name('health.live');
Route::get('/health/ready', [HealthController::class, 'ready'])->name('health.ready');

Route::post('/locale', [ProfileController::class, 'locale'])->name('locale');

// Logos used in notification e-mails (random key, no tokens).
Route::get('/branding/logo/{key}', [BrandingController::class, 'logo'])->where('key', '[A-Za-z0-9\-]+')->name('branding.logo');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::get('/forgot-password', [AuthController::class, 'showForgot'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendResetLink'])->middleware('throttle:login')->name('password.email');
    Route::get('/reset-password/{token}', [AuthController::class, 'showReset'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'reset'])->middleware('throttle:login')->name('password.update');
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/two-factor', [AuthController::class, 'showChallenge'])->name('two-factor.challenge');
    Route::post('/two-factor', [AuthController::class, 'challenge'])->middleware('throttle:login');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
});

Route::middleware(['auth', 'active', '2fa'])->group(function () {
    Route::get('/', DashboardController::class)->name('dashboard');

    Route::resource('customers', CustomerController::class);
    Route::resource('sites', SiteController::class);

    Route::resource('firewalls', FirewallController::class);
    Route::post('firewalls/{firewall}/test', [FirewallController::class, 'test'])->name('firewalls.test');
    Route::post('firewalls/{firewall}/import', [FirewallController::class, 'import'])->name('firewalls.import');
    Route::post('firewalls/{firewall}/rebuild', [FirewallController::class, 'rebuild'])->name('firewalls.rebuild');

    Route::get('gateways', [GatewayController::class, 'index'])->name('gateways.index');
    Route::get('gateways/{gateway}', [GatewayController::class, 'show'])->name('gateways.show');
    Route::put('gateways/{gateway}', [GatewayController::class, 'update'])->name('gateways.update');
    Route::get('gateways/{gateway}/chart', [GatewayController::class, 'chart'])->name('gateways.chart');

    Route::get('groups', [GroupController::class, 'index'])->name('groups.index');
    Route::get('groups/{group}', [GroupController::class, 'show'])->name('groups.show');

    Route::get('failover', [FailoverController::class, 'index'])->name('failover.index');
    Route::get('failover/{episode}', [FailoverController::class, 'show'])->name('failover.show');
    Route::get('outages', [OutageController::class, 'index'])->name('outages.index');
    Route::get('events', [EventController::class, 'index'])->name('events.index');
    Route::get('events/{event}', [EventController::class, 'show'])->name('events.show');

    Route::get('statistics', [StatisticsController::class, 'index'])->name('statistics.index');
    Route::get('statistics/export', [StatisticsController::class, 'export'])->name('statistics.export');

    Route::resource('collectors', CollectorController::class);
    Route::post('collectors/{collector}/registration-token', [CollectorController::class, 'registrationToken'])->name('collectors.token');
    Route::post('collectors/{collector}/rotate', [CollectorController::class, 'rotate'])->name('collectors.rotate');
    Route::post('collectors/{collector}/revoke', [CollectorController::class, 'revoke'])->name('collectors.revoke');
    Route::post('collectors/{collector}/toggle', [CollectorController::class, 'toggle'])->name('collectors.toggle');

    Route::get('warnings', [WarningController::class, 'index'])->name('warnings.index');
    Route::post('warnings/{warning}/acknowledge', [WarningController::class, 'acknowledge'])->name('warnings.acknowledge');

    Route::prefix('notifications')->name('notifications.')->group(function () {
        Route::get('/', [NotificationController::class, 'index'])->name('index');
        Route::get('incidents/{uuid}', [NotificationController::class, 'incident'])->name('incidents.show');

        Route::get('profiles', [TransportProfileController::class, 'index'])->name('profiles.index');
        Route::get('profiles/create', [TransportProfileController::class, 'create'])->name('profiles.create');
        Route::post('profiles', [TransportProfileController::class, 'store'])->name('profiles.store');
        Route::get('profiles/{profile}/edit', [TransportProfileController::class, 'edit'])->name('profiles.edit');
        Route::put('profiles/{profile}', [TransportProfileController::class, 'update'])->name('profiles.update');
        Route::delete('profiles/{profile}', [TransportProfileController::class, 'destroy'])->name('profiles.destroy');
        Route::post('profiles/{profile}/test', [TransportProfileController::class, 'test'])->middleware('throttle:notification-test')->name('profiles.test');

        Route::get('recipients', [RecipientController::class, 'index'])->name('recipients.index');
        Route::post('recipients', [RecipientController::class, 'storeRecipient'])->name('recipients.store');
        Route::put('recipients/{recipient}', [RecipientController::class, 'updateRecipient'])->name('recipients.update');
        Route::delete('recipients/{recipient}', [RecipientController::class, 'destroyRecipient'])->name('recipients.destroy');
        Route::post('groups', [RecipientController::class, 'storeGroup'])->name('groups.store');
        Route::put('groups/{group}', [RecipientController::class, 'updateGroup'])->name('groups.update');
        Route::delete('groups/{group}', [RecipientController::class, 'destroyGroup'])->name('groups.destroy');

        Route::get('rules', [NotificationRuleController::class, 'index'])->name('rules.index');
        Route::get('rules/create', [NotificationRuleController::class, 'create'])->name('rules.create');
        Route::post('rules', [NotificationRuleController::class, 'store'])->name('rules.store');
        Route::get('rules/{rule}/edit', [NotificationRuleController::class, 'edit'])->name('rules.edit');
        Route::put('rules/{rule}', [NotificationRuleController::class, 'update'])->name('rules.update');
        Route::delete('rules/{rule}', [NotificationRuleController::class, 'destroy'])->name('rules.destroy');

        Route::get('templates', [NotificationTemplateController::class, 'index'])->name('templates.index');
        Route::get('templates/edit', [NotificationTemplateController::class, 'edit'])->name('templates.edit');
        Route::post('templates', [NotificationTemplateController::class, 'save'])->name('templates.save');
        Route::post('templates/preview', [NotificationTemplateController::class, 'preview'])->name('templates.preview');
        Route::post('templates/test', [NotificationTemplateController::class, 'test'])->middleware('throttle:notification-test')->name('templates.test');
        Route::post('templates/{template}/reset', [NotificationTemplateController::class, 'reset'])->name('templates.reset');
        Route::post('templates/{template}/activate', [NotificationTemplateController::class, 'activate'])->name('templates.activate');
        Route::post('templates/{template}/duplicate', [NotificationTemplateController::class, 'duplicate'])->name('templates.duplicate');
        Route::post('templates/{template}/versions/{version}/restore', [NotificationTemplateController::class, 'restore'])->name('templates.restore');
        Route::delete('templates/{template}', [NotificationTemplateController::class, 'destroy'])->name('templates.destroy');

        Route::get('reports', [ReportScheduleController::class, 'index'])->name('reports.index');
        Route::get('reports/create', [ReportScheduleController::class, 'create'])->name('reports.create');
        Route::post('reports', [ReportScheduleController::class, 'store'])->name('reports.store');
        Route::get('reports/{schedule}/edit', [ReportScheduleController::class, 'edit'])->name('reports.edit');
        Route::put('reports/{schedule}', [ReportScheduleController::class, 'update'])->name('reports.update');
        Route::delete('reports/{schedule}', [ReportScheduleController::class, 'destroy'])->name('reports.destroy');
        Route::post('reports/{schedule}/generate', [ReportScheduleController::class, 'generate'])->middleware('throttle:notification-test')->name('reports.generate');
        Route::get('report-runs/{run}', [ReportScheduleController::class, 'show'])->name('reports.runs.show');
        Route::get('report-runs/{run}/{format}', [ReportScheduleController::class, 'download'])->whereIn('format', ['pdf', 'csv'])->name('reports.runs.download');

        Route::get('deliveries', [DeliveryLogController::class, 'index'])->name('deliveries.index');
        Route::get('deliveries/export', [DeliveryLogController::class, 'export'])->name('deliveries.export');
        Route::get('deliveries/{delivery}', [DeliveryLogController::class, 'show'])->name('deliveries.show');
        Route::get('deliveries/{delivery}/body', [DeliveryLogController::class, 'body'])->name('deliveries.body');
        Route::post('deliveries/{delivery}/resend', [DeliveryLogController::class, 'resend'])->name('deliveries.resend');
    });
    Route::post('customers/{customer}/logo', [BrandingController::class, 'customerLogo'])->name('customers.logo');
    Route::post('settings/logo', [BrandingController::class, 'appLogo'])->name('settings.logo');

    Route::get('maintenance', [MaintenanceController::class, 'index'])->name('maintenance.index');
    Route::post('maintenance', [MaintenanceController::class, 'store'])->name('maintenance.store');
    Route::delete('maintenance/{window}', [MaintenanceController::class, 'destroy'])->name('maintenance.destroy');

    Route::resource('users', UserController::class)->except(['show', 'destroy']);
    Route::post('users/{user}/toggle', [UserController::class, 'toggle'])->name('users.toggle');

    Route::get('profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('profile/password', [ProfileController::class, 'password'])->name('profile.password');
    Route::post('profile/two-factor', [ProfileController::class, 'enableTwoFactor'])->name('profile.2fa.enable');
    Route::post('profile/two-factor/confirm', [ProfileController::class, 'confirmTwoFactor'])->name('profile.2fa.confirm');
    Route::delete('profile/two-factor', [ProfileController::class, 'disableTwoFactor'])->name('profile.2fa.disable');
    Route::post('profile/tokens', [ProfileController::class, 'createToken'])->name('profile.tokens.store');
    Route::delete('profile/tokens/{token}', [ProfileController::class, 'deleteToken'])->name('profile.tokens.destroy');

    Route::get('settings', [SystemController::class, 'settings'])->name('settings.index');
    Route::put('settings', [SystemController::class, 'updateSettings'])->name('settings.update');
    Route::get('system', [SystemController::class, 'status'])->name('system.status');
    Route::get('audit', [AuditController::class, 'index'])->name('audit.index');
});
