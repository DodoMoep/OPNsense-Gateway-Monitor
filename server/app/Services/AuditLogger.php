<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Audit trail. Secrets are stripped recursively before persisting.
 */
class AuditLogger
{
    private const SECRET_KEYS = ['password', 'password_confirmation', 'api_key', 'api_secret', 'token', 'access_token',
        'registration_token', 'secret', 'two_factor_secret', 'recovery_codes', 'ca_certificate', 'authorization', 'config'];

    /**
     * @param  array<string,mixed>  $changes
     */
    public function log(string $action, ?Model $subject = null, array $changes = [], ?int $userId = null, ?int $customerId = null): void
    {
        $request = request();
        AuditLog::create([
            'user_id' => $userId ?? Auth::id(),
            'customer_id' => $customerId ?? ($subject?->getAttribute('customer_id')),
            'action' => $action,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'changes' => self::sanitize($changes) ?: null,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function sanitize(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SECRET_KEYS, true)) {
                $data[$key] = $value === null || $value === '' ? $value : '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = self::sanitize($value);
            }
        }

        return $data;
    }

    /**
     * Changes of a model being updated (dirty attributes) in sanitized form.
     *
     * @return array<string, array{old:mixed,new:mixed}>
     */
    public static function diff(Model $model): array
    {
        $changes = [];
        foreach ($model->getDirty() as $key => $new) {
            if (in_array($key, ['updated_at', 'created_at'], true)) {
                continue;
            }
            $changes[$key] = ['old' => $model->getOriginal($key), 'new' => $new];
        }

        return self::sanitize($changes);
    }
}
