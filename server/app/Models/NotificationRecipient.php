<?php

namespace App\Models;

use App\Models\Concerns\CustomerOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Notification recipient without user account (customer-bound or global = internal).
 */
class NotificationRecipient extends Model
{
    use CustomerOwned;

    protected $guarded = ['id'];

    protected $casts = [
        'is_enabled' => 'boolean',
    ];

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

    /** @return BelongsToMany<NotificationRecipientGroup, $this> */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(NotificationRecipientGroup::class, 'notification_recipient_group_members');
    }
}
