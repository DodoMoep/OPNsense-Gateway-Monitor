<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GatewayOutage extends Model
{
    use TenantScoped;

    protected $table = 'gateway_outages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'start_lower_bound' => 'datetime',
            'ended_at' => 'datetime',
            'evidence' => 'array',
        ];
    }

    public static function tenantColumns(): array
    {
        return ['firewall' => 'firewall_id'];
    }

    /** @return BelongsTo<Gateway, $this> */
    public function gateway(): BelongsTo
    {
        return $this->belongsTo(Gateway::class);
    }

    /** @return BelongsTo<Firewall, $this> */
    public function firewall(): BelongsTo
    {
        return $this->belongsTo(Firewall::class);
    }

    /** @return BelongsTo<RawLog, $this> */
    public function startLog(): BelongsTo
    {
        return $this->belongsTo(RawLog::class, 'start_raw_log_id');
    }

    /** @return BelongsTo<RawLog, $this> */
    public function endLog(): BelongsTo
    {
        return $this->belongsTo(RawLog::class, 'end_raw_log_id');
    }
}
