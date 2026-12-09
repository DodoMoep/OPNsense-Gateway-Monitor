<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One send attempt of a delivery (history for the delivery log).
 */
class NotificationDeliveryAttempt extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'diagnostics' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /** @return BelongsTo<NotificationDelivery, $this> */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(NotificationDelivery::class, 'notification_delivery_id');
    }

    /** @return BelongsTo<TransportProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(TransportProfile::class, 'transport_profile_id');
    }
}
