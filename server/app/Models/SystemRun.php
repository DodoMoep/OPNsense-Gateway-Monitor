<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SystemRun extends Model
{
    protected $table = 'system_runs';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = [
        'result' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}
