<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RawLog extends Model
{
    use TenantScoped;

    protected $table = 'raw_logs';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'logged_at' => 'datetime',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
            'timestamp_ambiguous' => 'boolean',
        ];
    }

    public static function tenantColumns(): array
    {
        return ['firewall' => 'firewall_id'];
    }

    public function firewall(): BelongsTo
    {
        return $this->belongsTo(Firewall::class);
    }

    public function importRun(): BelongsTo
    {
        return $this->belongsTo(ImportRun::class);
    }
}
