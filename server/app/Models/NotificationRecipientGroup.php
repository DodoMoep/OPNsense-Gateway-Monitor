<?php

namespace App\Models;

use App\Models\Concerns\CustomerOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Freely defined recipient group (internal IT, customer IT, management, on-call, site contacts).
 */
class NotificationRecipientGroup extends Model
{
    use CustomerOwned;

    protected $guarded = ['id'];

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsToMany<NotificationRecipient, $this> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(NotificationRecipient::class, 'notification_recipient_group_members');
    }
}
