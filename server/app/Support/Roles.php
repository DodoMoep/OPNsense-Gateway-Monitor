<?php

namespace App\Support;

use App\Models\User;

/**
 * Role and permission catalogue (brief section 25).
 */
final class Roles
{
    public const SUPER_ADMIN = 'super-admin';

    public const ADMIN = 'admin';

    public const OPERATOR = 'operator';

    public const VIEWER = 'viewer';

    public const CUSTOMER_VIEWER = 'customer-viewer';

    public const ALL = [self::SUPER_ADMIN, self::ADMIN, self::OPERATOR, self::VIEWER, self::CUSTOMER_VIEWER];

    /** @var list<string> */
    public const PERMISSIONS = [
        'monitoring.view',
        'customers.manage',
        'sites.manage',
        'firewalls.manage',
        'firewalls.credentials',
        'collectors.manage',
        'notifications.view',
        'notifications.manage',
        'notifications.test',
        'notifications.resend',
        'notification-logs.view',
        'mail-profiles.view',
        'mail-profiles.manage',
        'recipients.view',
        'recipients.manage',
        'notification-templates.view',
        'notification-templates.manage',
        'reports.view',
        'reports.manage',
        'reports.generate',
        'maintenance.manage',
        'sync.trigger',
        'warnings.acknowledge',
        'users.manage',
        'settings.manage',
        'system.view',
        'audit.view',
        'statistics.export',
        'api.tokens',
    ];

    /**
     * @return array<string, list<string>>
     */
    public static function matrix(): array
    {
        return [
            self::SUPER_ADMIN => self::PERMISSIONS,
            self::ADMIN => [
                'monitoring.view', 'customers.manage', 'sites.manage', 'firewalls.manage',
                'firewalls.credentials', 'collectors.manage', 'notifications.manage',
                'notifications.view', 'notifications.test', 'notifications.resend', 'notification-logs.view',
                'mail-profiles.view', 'mail-profiles.manage', 'recipients.view', 'recipients.manage',
                'notification-templates.view', 'notification-templates.manage',
                'reports.view', 'reports.manage', 'reports.generate',
                'maintenance.manage', 'sync.trigger', 'warnings.acknowledge', 'users.manage',
                'audit.view', 'statistics.export', 'api.tokens',
            ],
            self::OPERATOR => [
                'monitoring.view', 'maintenance.manage', 'sync.trigger', 'warnings.acknowledge',
                'statistics.export', 'api.tokens',
                'notifications.view', 'notifications.test', 'notification-logs.view', 'recipients.view',
                'mail-profiles.view', 'notification-templates.view', 'reports.view', 'reports.generate',
            ],
            self::VIEWER => ['monitoring.view', 'statistics.export', 'notifications.view', 'reports.view'],
            self::CUSTOMER_VIEWER => ['monitoring.view', 'reports.view'],
        ];
    }

    /**
     * Roles a given role may assign to other users (no privilege escalation).
     *
     * @return list<string>
     */
    public static function assignableBy(User $user): array
    {
        if ($user->hasRole(self::SUPER_ADMIN)) {
            return self::ALL;
        }
        if ($user->hasRole(self::ADMIN)) {
            return [self::OPERATOR, self::VIEWER, self::CUSTOMER_VIEWER];
        }

        return [];
    }
}
