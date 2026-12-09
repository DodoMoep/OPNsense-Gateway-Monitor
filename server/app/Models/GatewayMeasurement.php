<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GatewayMeasurement extends Model
{
    protected $table = 'gateway_measurements';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'measured_at' => 'datetime',
            'rtt_ms' => 'float',
            'rttd_ms' => 'float',
            'loss_pct' => 'float',
        ];
    }

    /** @return BelongsTo<Gateway, $this> */
    public function gateway(): BelongsTo
    {
        return $this->belongsTo(Gateway::class);
    }
}
