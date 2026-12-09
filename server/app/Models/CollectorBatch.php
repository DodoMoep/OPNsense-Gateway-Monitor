<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CollectorBatch extends Model
{
    protected $table = 'collector_batches';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'result' => 'array',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
            'oldest_observed_at' => 'datetime',
            'newest_observed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Collector, $this> */
    public function collector(): BelongsTo
    {
        return $this->belongsTo(Collector::class);
    }
}
