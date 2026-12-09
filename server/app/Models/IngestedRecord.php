<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Model;

class IngestedRecord extends Model
{
    use TenantScoped;

    protected $table = 'ingested_records';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'observed_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }

    public static function tenantColumns(): array
    {
        return ['firewall' => 'firewall_id'];
    }
}
