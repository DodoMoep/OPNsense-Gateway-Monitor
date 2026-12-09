<?php

namespace App\OpnSense;

use JsonException;

/**
 * Structural validation of OPNsense responses. Unknown fields are always tolerated;
 * missing optional fields are tolerated; only the fields required for processing are checked.
 */
final class ResponseValidator
{
    /**
     * Decode a response body robustly (UTF-8 BOM, empty property names, big payloads).
     *
     * @return array<mixed>|null
     */
    public static function decode(string $body): ?array
    {
        $body = ltrim($body, "\xEF\xBB\xBF \t\r\n");
        if ($body === '') {
            return null;
        }
        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * @param  array<mixed>  $data
     * @return string|null error message or null when valid
     */
    public static function validate(Endpoint $endpoint, array $data): ?string
    {
        // OPNsense reports some failures with HTTP 200 and an error body.
        if (isset($data['errorMessage']) && is_string($data['errorMessage'])) {
            return 'api: '.mb_substr($data['errorMessage'], 0, 200);
        }
        if (($data['status'] ?? null) === 'failed' || ($data['result'] ?? null) === 'failed') {
            return 'api: status failed';
        }

        return match ($endpoint) {
            Endpoint::GatewayStatus => self::listOf($data['items'] ?? null, ['name'], 'items'),
            Endpoint::Routes => self::routes($data),
            Endpoint::GatewayLog, Endpoint::SystemLog => self::logs($data),
            Endpoint::GatewayConfig, Endpoint::GroupConfig => self::listOf($data['rows'] ?? null, ['name'], 'rows'),
            Endpoint::RoutingSettings => is_array($data['gateways']['gateway_item'] ?? null)
                ? null : 'missing gateways.gateway_item',
        };
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function routes(array $data): ?string
    {
        // get_routes returns a JSON list; tolerate a {"rows": [...]} wrapper as well.
        $rows = array_is_list($data) ? $data : ($data['rows'] ?? null);

        return self::listOf($rows, ['destination', 'gateway'], 'routes');
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function logs(array $data): ?string
    {
        if (! array_key_exists('rows', $data)) {
            return 'missing rows';
        }

        return self::listOf($data['rows'], ['timestamp', 'line'], 'rows');
    }

    /**
     * @param  list<string>  $required
     */
    private static function listOf(mixed $rows, array $required, string $name): ?string
    {
        if (! is_array($rows) || ($rows !== [] && ! array_is_list($rows))) {
            return "{$name} is not a list";
        }
        foreach ($rows as $i => $row) {
            if (! is_array($row)) {
                return "{$name}[{$i}] is not an object";
            }
            foreach ($required as $field) {
                if (! array_key_exists($field, $row)) {
                    return "{$name}[{$i}] missing {$field}";
                }
            }
        }

        return null;
    }

    /**
     * Rows of the routes response regardless of wrapper.
     *
     * @param  array<mixed>  $data
     * @return list<array<string,mixed>>
     */
    public static function routeRows(array $data): array
    {
        $rows = array_is_list($data) ? $data : ($data['rows'] ?? []);

        return array_values(array_filter($rows, 'is_array'));
    }
}
