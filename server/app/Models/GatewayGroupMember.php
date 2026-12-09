<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GatewayGroupMember extends Model
{
    protected $table = 'gateway_group_members';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_missing' => 'boolean',
            'tier' => 'integer',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(GatewayGroup::class, 'gateway_group_id');
    }

    public function gateway(): BelongsTo
    {
        return $this->belongsTo(Gateway::class);
    }
}
