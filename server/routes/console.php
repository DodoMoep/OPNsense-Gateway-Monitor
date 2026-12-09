<?php

use App\Models\Event;
use App\Services\EventRecorder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

/*
 * Scheduler (container "scheduler" runs `php artisan schedule:work`).
 * All tasks use withoutOverlapping/onOneServer so multiple scheduler replicas are safe.
 * Failed tasks become system events (notifications via global rules).
 */
$failed = fn (string $task) => function () use ($task) {
    app(EventRecorder::class)->system(Event::SYSTEM_TASK_FAILED, "Scheduled task {$task} failed", 'task:'.$task.':'.now()->format('YmdH'), ['task' => $task]);
};

Schedule::command('ogm:poll')->everyTenSeconds()->withoutOverlapping(2)->onOneServer()->onFailure($failed('poll'));
Schedule::command('ogm:evaluate')->everyMinute()->withoutOverlapping(5)->onOneServer()->onFailure($failed('evaluate'));
Schedule::command('ogm:notifications')->everyMinute()->withoutOverlapping(5)->onOneServer()->onFailure($failed('notifications'));
Schedule::command('ogm:aggregate')->hourlyAt(5)->withoutOverlapping(120)->onOneServer()->onFailure($failed('aggregation'));
Schedule::command('ogm:retention')->dailyAt('03:30')->withoutOverlapping(240)->onOneServer()->onFailure($failed('retention'));
Schedule::command('queue:prune-failed --hours=720')->daily()->onOneServer();
Schedule::call(fn () => Cache::forever('ogm:scheduler:last_run', now()->toIso8601ZuluString()))
    ->name('scheduler-heartbeat')->everyMinute()->onOneServer();
