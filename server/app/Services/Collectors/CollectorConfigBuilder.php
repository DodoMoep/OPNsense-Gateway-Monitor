<?php

namespace App\Services\Collectors;

use App\Models\Collector;
use App\Models\CollectorConfiguration;
use App\Models\Firewall;
use App\OpnSense\Endpoint;
use Illuminate\Support\Facades\DB;

/**
 * Builds the central configuration delivered to a collector (brief section 17).
 *
 * The version is incremented whenever the effective configuration (including credentials)
 * changes. Stored snapshots never contain secrets: credentials are represented by a hash.
 */
class CollectorConfigBuilder
{
    /**
     * @return array<string,mixed> full configuration including secrets (for delivery only)
     */
    public function build(Collector $collector): array
    {
        $firewalls = Firewall::query()->where('collector_id', $collector->id)
            ->where('monitoring_mode', Firewall::MODE_COLLECTOR)->where('is_enabled', true)
            ->with(['site', 'site.customer'])->orderBy('id')->get();

        $config = [
            'protocol_version' => 1,
            'collector' => [
                'uuid' => $collector->uuid,
                'name' => $collector->name,
            ],
            'heartbeat_interval' => (int) $collector->heartbeat_interval,
            'config_check_interval' => (int) config('ogm.intervals.collector_config_check'),
            'buffer' => [
                'max_days' => (int) $collector->buffer_days,
                'max_mb' => (int) $collector->buffer_max_mb,
            ],
            'sync' => [
                'batch_size' => min((int) $collector->batch_size, (int) config('ogm.collector.max_batch_records')),
                'parallelism' => max(1, min(4, (int) $collector->sync_parallelism)),
                'compression' => 'gzip',
            ],
            'logs' => [
                'streams' => array_map(fn ($s) => ['log_type' => $s[0], 'search_phrase' => $s[1]], (array) config('ogm.logs.streams')),
                'page_size' => (int) config('ogm.logs.page_size'),
                'overlap_seconds' => (int) config('ogm.logs.overlap_seconds'),
                'max_pages_incremental' => (int) config('ogm.logs.max_pages_incremental'),
                'max_pages_initial' => (int) config('ogm.logs.max_pages_initial'),
                'initial_lookback_days' => (int) config('ogm.logs.initial_lookback_days'),
            ],
            'firewalls' => $firewalls->map(fn (Firewall $fw) => $this->firewall($fw))->values()->all(),
        ];

        return $config;
    }

    /**
     * @return array<string,mixed>
     */
    private function firewall(Firewall $firewall): array
    {
        $intervals = [];
        foreach (Endpoint::cases() as $endpoint) {
            $intervals[$endpoint->value] = $firewall->interval($endpoint->intervalKey());
        }
        $reimport = $firewall->collector_reimport;

        return [
            'id' => $firewall->id,
            'name' => $firewall->name,
            'base_url' => $firewall->base_url,
            'api_key' => (string) $firewall->api_key,
            'api_secret' => (string) $firewall->api_secret,
            'verify_tls' => (bool) $firewall->verify_tls,
            'allow_insecure_tls' => (bool) ($firewall->allow_insecure_tls && ! $firewall->verify_tls),
            'ca_certificate' => $firewall->ca_certificate,
            'timeout_seconds' => (int) $firewall->timeout_seconds,
            'timezone' => $firewall->effectiveTimezone(),
            'intervals' => $intervals,
            'functions' => array_map(fn (Endpoint $e) => $e->value, Endpoint::cases()),
            'maintenance' => (bool) $firewall->maintenance_mode,
            'reimport' => is_array($reimport) ? $reimport : null,
        ];
    }

    /**
     * Ensures a configuration version exists for the current effective configuration and
     * returns [version, full configuration].
     *
     * @return array{0:int, 1:array<string,mixed>}
     */
    public function current(Collector $collector): array
    {
        $config = $this->build($collector);
        $hash = hash('sha256', json_encode($config));

        return DB::transaction(function () use ($collector, $config, $hash) {
            $collector = Collector::query()->lockForUpdate()->findOrFail($collector->id);
            $latest = CollectorConfiguration::query()->where('collector_id', $collector->id)->orderByDesc('version')->first();
            if ($latest !== null && $latest->config_hash === $hash) {
                return [$latest->version, ['version' => $latest->version] + $config];
            }
            $version = ($latest->version ?? 0) + 1;
            CollectorConfiguration::create([
                'collector_id' => $collector->id,
                'version' => $version,
                'config_hash' => $hash,
                'config' => self::redact($config),
                'created_at' => now(),
            ]);
            $collector->forceFill(['config_version' => $version, 'firewall_count' => count($config['firewalls'])])->save();

            return [$version, ['version' => $version] + $config];
        });
    }

    /**
     * @param  array<string,mixed>  $config
     * @return array<string,mixed>
     */
    public static function redact(array $config): array
    {
        foreach ($config['firewalls'] ?? [] as $i => $fw) {
            foreach (['api_key', 'api_secret'] as $secret) {
                $config['firewalls'][$i][$secret] = isset($fw[$secret]) && $fw[$secret] !== '' ? 'sha256:'.substr(hash('sha256', (string) $fw[$secret]), 0, 12) : null;
            }
        }

        return $config;
    }
}
