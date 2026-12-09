<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

/*
 * Scheduler (container "scheduler" runs `php artisan schedule:work`).
 * All tasks use withoutOverlapping/onOneServer so multiple scheduler replicas are safe.
 */
Schedule::command('ogm:poll')->everyTenSeconds()->withoutOverlapping(2)->onOneServer();
Schedule::command('ogm:evaluate')->everyMinute()->withoutOverlapping(5)->onOneServer();
Schedule::command('ogm:notifications')->everyMinute()->withoutOverlapping(5)->onOneServer();
Schedule::command('ogm:aggregate')->hourlyAt(5)->withoutOverlapping(120)->onOneServer();
Schedule::command('ogm:retention')->dailyAt('03:30')->withoutOverlapping(240)->onOneServer();
Schedule::command('queue:prune-failed --hours=720')->daily()->onOneServer();
Schedule::call(fn () => Cache::forever('ogm:scheduler:last_run', now()->toIso8601ZuluString()))
    ->name('scheduler-heartbeat')->everyMinute()->onOneServer();
