<?php

namespace App\Console\Commands;

use App\Services\HealthService;
use Illuminate\Console\Command;

/**
 * Container healthcheck: `ogm:health` (liveness) / `ogm:health --ready` (readiness).
 */
class HealthCommand extends Command
{
    protected $signature = 'ogm:health {--ready : Check database, Redis and migrations}';

    protected $description = 'Liveness/readiness check for container healthchecks';

    public function handle(HealthService $health): int
    {
        $result = $this->option('ready') ? $health->readiness() : $health->liveness();
        $this->line(json_encode($result));

        return $result['status'] === 'ok' ? self::SUCCESS : self::FAILURE;
    }
}
