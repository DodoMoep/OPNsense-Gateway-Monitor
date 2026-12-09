<?php

namespace App\Services\Notifications;

use App\Models\Setting;

/**
 * Notification settings: values changed in the web interface (settings table, cached 60 s)
 * take effect without restarting workers; otherwise config/ogm.php.
 */
final class NotificationSettings
{
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = Setting::read('ogm.notifications.'.$key);

        return $value ?? config('ogm.notifications.'.$key, $default);
    }

    public static function int(string $key, int $default = 0): int
    {
        return (int) self::get($key, $default);
    }

    public static function bool(string $key): bool
    {
        return (bool) self::get($key, false);
    }
}
