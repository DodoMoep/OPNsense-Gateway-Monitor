<?php

namespace App\Ingestion\Logs;

/**
 * Log fingerprint (ADR-0003). Must stay byte-identical to collector/internal/logs/fingerprint.go;
 * the shared test vector lives in test-fixtures/opnsense/synthetic/fingerprint-vectors.json.
 */
final class Fingerprint
{
    private const SEP = "\x1f";

    /**
     * @param  array<string,mixed>  $row
     */
    public static function baseKey(string $logType, array $row): string
    {
        return implode(self::SEP, [
            $logType,
            (string) ($row['timestamp'] ?? ''),
            (string) ($row['facility'] ?? ''),
            (string) ($row['severity'] ?? ''),
            (string) ($row['process_name'] ?? ''),
            (string) ($row['pid'] ?? ''),
            (string) ($row['line'] ?? ''),
        ]);
    }

    /**
     * @param  array<string,mixed>  $row
     */
    public static function compute(int $firewallId, string $logType, array $row, int $occurrence): string
    {
        return hash('sha256', $firewallId.self::SEP.self::baseKey($logType, $row).self::SEP.$occurrence);
    }
}
