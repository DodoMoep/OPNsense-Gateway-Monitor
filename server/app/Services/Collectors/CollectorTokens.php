<?php

namespace App\Services\Collectors;

use App\Models\Collector;
use App\Models\CollectorCredential;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Collector credentials. Only SHA-256 hashes are stored; plaintext tokens are shown once.
 *
 * Token format: ogmc_<type>_<40 random chars>; the prefix allows secret scanners to detect
 * leaked tokens.
 */
class CollectorTokens
{
    public const TYPE_REGISTRATION = 'registration';

    public const TYPE_ACCESS = 'access';

    public function issueRegistrationToken(Collector $collector, ?int $userId = null): string
    {
        // A new registration token invalidates previous unused ones.
        CollectorCredential::query()->where('collector_id', $collector->id)->where('type', self::TYPE_REGISTRATION)
            ->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);

        $ttl = (int) config('ogm.collector.registration_token_ttl_hours');

        return $this->issue($collector, self::TYPE_REGISTRATION, CarbonImmutable::now()->addHours($ttl), $userId);
    }

    public function issueAccessToken(Collector $collector): string
    {
        return $this->issue($collector, self::TYPE_ACCESS, null, null);
    }

    private function issue(Collector $collector, string $type, ?CarbonImmutable $expiresAt, ?int $userId): string
    {
        $token = 'ogmc_'.($type === self::TYPE_REGISTRATION ? 'reg' : 'acc').'_'.Str::random(40);
        CollectorCredential::create([
            'collector_id' => $collector->id,
            'type' => $type,
            'token_hash' => hash('sha256', $token),
            'token_prefix' => substr($token, 0, 12),
            'expires_at' => $expiresAt,
            'created_by' => $userId,
        ]);

        return $token;
    }

    public function find(string $token, string $type): ?CollectorCredential
    {
        if (! str_starts_with($token, 'ogmc_') || strlen($token) > 128) {
            return null;
        }
        $credential = CollectorCredential::query()->where('token_hash', hash('sha256', $token))
            ->where('type', $type)->whereNull('revoked_at')->first();
        if ($credential === null) {
            return null;
        }
        if ($credential->expires_at !== null && $credential->expires_at->isPast()) {
            return null;
        }
        if ($type === self::TYPE_REGISTRATION && $credential->used_at !== null) {
            return null;
        }

        return $credential;
    }

    /**
     * Rotation: issue a new access token; the old ones are revoked once the new one is used.
     */
    public function rotate(Collector $collector): string
    {
        return DB::transaction(function () use ($collector) {
            $token = $this->issueAccessToken($collector);
            $collector->forceFill(['rotation_requested' => false])->save();

            return $token;
        });
    }

    /**
     * Called on first successful use of an access token: older access tokens are revoked.
     */
    public function markUsed(CollectorCredential $credential): void
    {
        if ($credential->last_used_at === null) {
            CollectorCredential::query()->where('collector_id', $credential->collector_id)
                ->where('type', self::TYPE_ACCESS)->where('id', '<', $credential->id)->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
        }
        if ($credential->last_used_at === null || $credential->last_used_at->lt(now()->subMinute())) {
            $credential->forceFill(['last_used_at' => now()])->save();
        }
    }

    public function revokeAll(Collector $collector): void
    {
        CollectorCredential::query()->where('collector_id', $collector->id)->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }
}
