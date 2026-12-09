<?php

namespace App\Console\Commands;

use App\Jobs\AnalyzeFirewall;
use App\Jobs\ImportFirewallLogs;
use App\Models\Firewall;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class ImportLogsCommand extends Command
{
    protected $signature = 'ogm:import-logs {firewall : Firewall ID}
        {--from= : Re-import from this date (UTC or with offset)}
        {--rebuild : Rebuild derived data (outages, failover) from --from afterwards}';

    protected $description = 'Manual historical log (re)import for a firewall (direct or collector mode)';

    public function handle(): int
    {
        $firewall = Firewall::find((int) $this->argument('firewall'));
        if ($firewall === null) {
            $this->error('Firewall not found.');

            return self::FAILURE;
        }
        $from = $this->option('from') ? CarbonImmutable::parse((string) $this->option('from'))->utc() : null;

        ImportFirewallLogs::request($firewall, $from, null);
        $this->info($firewall->monitoring_mode === Firewall::MODE_COLLECTOR
            ? 'Re-import requested from the collector (delivered with the next configuration check).'
            : 'Import job dispatched.');

        if ($this->option('rebuild') && $from !== null) {
            dispatch(AnalyzeFirewall::full($firewall->id, $from));
            $this->info('Rebuild of derived data dispatched.');
        }

        return self::SUCCESS;
    }
}
