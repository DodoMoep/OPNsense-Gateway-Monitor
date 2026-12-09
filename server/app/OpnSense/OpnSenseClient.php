<?php

namespace App\OpnSense;

use App\Models\Firewall;
use App\Security\BlockedTargetException;
use App\Security\TargetGuard;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Read-only OPNsense API client (adapter layer, brief section 8).
 *
 * Security properties:
 * - HTTP Basic auth with API key/secret; redirects are never followed, so credentials are
 *   never forwarded to another origin.
 * - TLS verification on by default; per-firewall custom CA; insecure mode only when the
 *   firewall explicitly allows it.
 * - Target address is checked by {@see TargetGuard} and pinned via CURLOPT_RESOLVE.
 * - Only GET/POST to the fixed endpoint catalogue; no write endpoints exist in this class.
 */
class OpnSenseClient
{
    public function __construct(
        private readonly Firewall $firewall,
        private readonly TargetGuard $guard,
    ) {}

    public static function for(Firewall $firewall): self
    {
        return new self($firewall, app(TargetGuard::class));
    }

    /**
     * @param  array<string,mixed>|null  $body  JSON body for POST endpoints
     */
    public function call(Endpoint $endpoint, ?array $body = null): ApiResult
    {
        $observedAt = CarbonImmutable::now('UTC');
        $start = hrtime(true);
        $elapsed = fn (): int => (int) ((hrtime(true) - $start) / 1_000_000);

        if (! $this->firewall->hasCredentials()) {
            return new ApiResult($endpoint, $observedAt, null, 0, null, ErrorClass::CONFIG, 'missing API credentials');
        }

        try {
            $request = $this->request();
        } catch (BlockedTargetException $e) {
            return new ApiResult($endpoint, $observedAt, null, $elapsed(), null, ErrorClass::BLOCKED, $e->reason);
        }

        $url = rtrim($this->firewall->base_url, '/').$endpoint->path();

        try {
            /** @var Response $response */
            $response = $endpoint->method() === 'POST'
                ? $request->asJson()->post($url, $body ?? [])
                : $request->get($url);
        } catch (ConnectionException $e) {
            return new ApiResult($endpoint, $observedAt, null, $elapsed(), null, self::classifyTransport($e->getMessage()), self::sanitize($e->getMessage()));
        } catch (Throwable $e) {
            return new ApiResult($endpoint, $observedAt, null, $elapsed(), null, self::classifyTransport($e->getMessage()), self::sanitize($e->getMessage()));
        }

        $status = $response->status();
        if ($errorClass = ErrorClass::fromHttpStatus($status)) {
            return new ApiResult($endpoint, $observedAt, $status, $elapsed(), null, $errorClass, 'HTTP '.$status);
        }

        $raw = $response->body();
        if (strlen($raw) > (int) config('ogm.http.max_response_bytes')) {
            return new ApiResult($endpoint, $observedAt, $status, $elapsed(), null, ErrorClass::FORMAT, 'response too large');
        }

        $data = ResponseValidator::decode($raw);
        if ($data === null) {
            return new ApiResult($endpoint, $observedAt, $status, $elapsed(), null, ErrorClass::FORMAT, 'invalid JSON');
        }
        if ($error = ResponseValidator::validate($endpoint, $data)) {
            $class = str_starts_with($error, 'api:') ? ErrorClass::API : ErrorClass::FORMAT;

            return new ApiResult($endpoint, $observedAt, $status, $elapsed(), null, $class, $error);
        }

        return new ApiResult($endpoint, $observedAt, $status, $elapsed(), $data, null, null);
    }

    /**
     * Log query (brief section 10).
     */
    public function logs(string $logType, int $page, int $rowCount, string $searchPhrase): ApiResult
    {
        return $this->call(Endpoint::forLogType($logType), [
            'current' => $page,
            'rowCount' => $rowCount,
            'sort' => (object) [],
            'searchPhrase' => $searchPhrase,
        ]);
    }

    private function request(): PendingRequest
    {
        $target = $this->guard->check($this->firewall->base_url, allowPrivate: true);

        $options = [
            'allow_redirects' => false,
            'verify' => $this->verifyOption(),
            'http_errors' => false,
        ];
        // Pin the resolved address (DNS rebinding protection) for hostnames.
        if (! filter_var($target['host'], FILTER_VALIDATE_IP) && defined('CURLOPT_RESOLVE')) {
            $ip = $target['ips'][0];
            $ipLiteral = str_contains($ip, ':') ? "[{$ip}]" : $ip;
            $options['curl'] = [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$ipLiteral}"]];
        }

        $timeout = max(1, (int) $this->firewall->timeout_seconds ?: (int) config('ogm.http.timeout'));

        return Http::withBasicAuth((string) $this->firewall->api_key, (string) $this->firewall->api_secret)
            ->acceptJson()
            ->withUserAgent('opnsense-gateway-monitor/'.config('app.version'))
            ->connectTimeout((int) config('ogm.http.connect_timeout'))
            ->timeout($timeout)
            ->withOptions($options);
    }

    private function verifyOption(): bool|string
    {
        if (! $this->firewall->verify_tls && $this->firewall->allow_insecure_tls) {
            return false;
        }
        if (filled($this->firewall->ca_certificate)) {
            return CaStore::path((string) $this->firewall->ca_certificate);
        }

        return true;
    }

    public static function classifyTransport(string $message): string
    {
        $m = strtolower($message);

        return match (true) {
            str_contains($m, 'curl error 28') || str_contains($m, 'timed out') || str_contains($m, 'timeout') => ErrorClass::TIMEOUT,
            str_contains($m, 'ssl') || str_contains($m, 'certificate') || str_contains($m, 'curl error 35')
                || str_contains($m, 'curl error 60') || str_contains($m, 'curl error 58') => ErrorClass::TLS,
            default => ErrorClass::NETWORK,
        };
    }

    /**
     * Strip URLs with potential credentials and limit length.
     */
    public static function sanitize(string $message): string
    {
        $message = preg_replace('#https?://[^\s]+#i', '[url]', $message) ?? $message;

        return mb_substr($message, 0, 300);
    }
}
