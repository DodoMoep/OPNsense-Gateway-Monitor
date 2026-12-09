<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GatewayGroupConfigurationSnapshot extends Model
{
    protected $table = 'gateway_group_configuration_snapshots';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'changes' => 'array',
            'valid_from' => 'datetime',
            'valid_to' => 'datetime',
        ];
    }

    /** @return BelongsTo<GatewayGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(GatewayGroup::class, 'gateway_group_id');
    }
}
