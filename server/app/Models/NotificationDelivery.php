<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One message (one transport, one set of recipients) and its delivery state.
 *
 * "accepted" means the SMTP server / Microsoft Graph (HTTP 202) / webhook accepted the message.
 * It does not confirm delivery to the mailbox. "delivery_unknown" means the connection broke
 * after the message may have been transmitted; it is never retried automatically.
 */
class NotificationDelivery extends Model
{
    public const PENDING = 'pending';

    public const QUEUED = 'queued';

    public const SENDING = 'sending';

    public const ACCEPTED = 'accepted';

    public const FAILED = 'failed';

    public const RETRY_SCHEDULED = 'retry_scheduled';

    public const DELIVERY_UNKNOWN = 'delivery_unknown';

    public const CANCELLED = 'cancelled';

    public const SUPPRESSED = 'suppressed';

    public const STATUSES = [
        self::PENDING, self::QUEUED, self::SENDING, self::ACCEPTED, self::FAILED,
        self::RETRY_SCHEDULED, self::DELIVERY_UNKNOWN, self::CANCELLED, self::SUPPRESSED,
    ];

    /** States in which the delivery still waits for (another) send attempt. */
    public const OPEN = [self::PENDING, self::QUEUED, self::RETRY_SCHEDULED];

    /** States an operator may resend. */
    public const RESENDABLE = [self::FAILED, self::DELIVERY_UNKNOWN, self::CANCELLED];

    public const KINDS = [
        'initial', 'update', 'repeat', 'escalation', 'recovery', 'notice', 'summary', 'report', 'test',
    ];

    protected $table = 'notification_deliveries';

    protected $guarded = ['id'];

    protected $hidden = ['body_html', 'body_text'];

    protected $casts = [
        'scheduled_for' => 'datetime',
        'sent_at' => 'datetime',
        'queued_at' => 'datetime',
        'last_attempt_at' => 'datetime',
        'next_attempt_at' => 'datetime',
        'body_expires_at' => 'datetime',
        'payload' => 'array',
        'recipients' => 'array',
        'resolution' => 'array',
        'is_test' => 'boolean',
        'attempts' => 'integer',
        'http_status' => 'integer',
    ];

    /**
     * Customer deliveries for the user's customers; global/system deliveries only for
     * unrestricted users.
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }
        $scope = $user->tenantScope();

        return $scope->unrestricted ? $query : $query->whereIn('notification_deliveries.customer_id', $scope->customerIds ?: [0]);
    }

    public function isVisibleTo(?User $user): bool
    {
        return static::query()->visibleTo($user)->whereKey($this->getKey())->exists();
    }

    /** @return BelongsTo<NotificationRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(NotificationRule::class, 'notification_rule_id');
    }

    /** @return BelongsTo<TransportProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(TransportProfile::class, 'transport_profile_id');
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return BelongsTo<NotificationIncident, $this> */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(NotificationIncident::class, 'notification_incident_id');
    }

    /** @return BelongsTo<ReportRun, $this> */
    public function reportRun(): BelongsTo
    {
        return $this->belongsTo(ReportRun::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Firewall, $this> */
    public function firewall(): BelongsTo
    {
        return $this->belongsTo(Firewall::class);
    }

    /** @return HasMany<NotificationDeliveryAttempt, $this> */
    public function attemptHistory(): HasMany
    {
        return $this->hasMany(NotificationDeliveryAttempt::class)->orderBy('attempt');
    }

    /**
     * @return list<string>
     */
    public function allAddresses(): array
    {
        $r = $this->recipients ?? [];

        return array_values(array_merge($r['to'] ?? [], $r['cc'] ?? [], $r['bcc'] ?? []));
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }
}
