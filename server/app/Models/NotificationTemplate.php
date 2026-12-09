<?php

namespace App\Models;

use App\Models\Concerns\CustomerOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Template override (subject, HTML, text) for one message kind and language.
 * Built-in defaults live in resources/notification-templates.
 */
class NotificationTemplate extends Model
{
    use CustomerOwned;

    public const KEYS = [
        'incident_opened', 'incident_updated', 'incident_repeat', 'incident_escalated', 'incident_resolved',
        'notice', 'offline_review', 'report', 'test',
    ];

    public const LOCALES = ['de', 'en'];

    protected $guarded = ['id'];

    protected $casts = [
        'is_active' => 'boolean',
        'version' => 'integer',
    ];

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<NotificationTemplateVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(NotificationTemplateVersion::class)->orderByDesc('version');
    }
}
