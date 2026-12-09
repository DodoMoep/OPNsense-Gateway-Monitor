<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImportRun extends Model
{
    use TenantScoped;

    protected $table = 'import_runs';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'anomalies' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'reached_watermark' => 'boolean',
            'reached_end' => 'boolean',
            'gap_detected' => 'boolean',
        ];
    }

    public static function tenantColumns(): array
    {
        return ['firewall' => 'firewall_id'];
    }

    /** @return BelongsTo<Firewall, $this> */
    public function firewall(): BelongsTo
    {
        return $this->belongsTo(Firewall::class);
    }
}
