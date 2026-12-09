<?php

namespace App\Models;

use App\Models\Concerns\CustomerOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReportRun extends Model
{
    use CustomerOwned;

    protected $guarded = ['id'];

    protected $casts = [
        'period_start' => 'datetime',
        'period_end' => 'datetime',
        'is_test' => 'boolean',
        'summary' => 'array',
        'files' => 'array',
        'files_expire_at' => 'datetime',
        'generated_at' => 'datetime',
    ];

    /** @return BelongsTo<ReportSchedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ReportSchedule::class, 'report_schedule_id');
    }

    /** @return HasMany<NotificationDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(NotificationDelivery::class);
    }
}
