<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * Aggregated gateway statistics. The concrete table is chosen via {@see forPeriod()}.
 */
class GatewayStatistic extends Model
{
    public const PERIODS = ['hourly', 'daily', 'monthly'];

    protected $table = 'gateway_statistics_hourly';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'period_start' => 'datetime',
            'computed_at' => 'datetime',
            'rtt_avg_ms' => 'float',
            'rtt_max_ms' => 'float',
            'loss_avg_pct' => 'float',
        ];
    }

    public static function forPeriod(string $period): Builder
    {
        if (! in_array($period, self::PERIODS, true)) {
            throw new InvalidArgumentException("Unknown period {$period}");
        }
        $model = new self;
        $model->setTable("gateway_statistics_{$period}");

        return $model->newQuery();
    }

    /** @return BelongsTo<Gateway, $this> */
    public function gateway(): BelongsTo
    {
        return $this->belongsTo(Gateway::class);
    }
}
