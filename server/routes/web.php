<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Web\AuditController;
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

    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('notifications/channels', [NotificationController::class, 'storeChannel'])->name('notifications.channels.store');
    Route::put('notifications/channels/{channel}', [NotificationController::class, 'updateChannel'])->name('notifications.channels.update');
    Route::delete('notifications/channels/{channel}', [NotificationController::class, 'destroyChannel'])->name('notifications.channels.destroy');
    Route::post('notifications/channels/{channel}/test', [NotificationController::class, 'testChannel'])->name('notifications.channels.test');
    Route::post('notifications/rules', [NotificationController::class, 'storeRule'])->name('notifications.rules.store');
    Route::put('notifications/rules/{rule}', [NotificationController::class, 'updateRule'])->name('notifications.rules.update');
    Route::delete('notifications/rules/{rule}', [NotificationController::class, 'destroyRule'])->name('notifications.rules.destroy');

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
