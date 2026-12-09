<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * To/CC/BCC assignment of a recipient or group to a rule (step 0), an escalation step
 * (step >= 1) or a report schedule.
 */
class NotificationRecipientAssignment extends Model
{
    public const RULE = 'rule';

    public const REPORT = 'report';

    public const FIELDS = ['to', 'cc', 'bcc'];

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'step' => 'integer',
    ];

    /** @return BelongsTo<NotificationRecipient, $this> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(NotificationRecipient::class, 'notification_recipient_id');
    }

    /** @return BelongsTo<NotificationRecipientGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(NotificationRecipientGroup::class, 'notification_recipient_group_id');
    }
}
