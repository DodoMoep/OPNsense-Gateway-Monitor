<?php

namespace App\Services\Notifications\Transport;

use App\Models\TransportProfile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * OAuth 2.0 client credentials for Microsoft Graph (client secret or certificate).
 * Tokens are cached encrypted until 5 minutes before expiry.
 */
class GraphTokenProvider
{
    public const SCOPE = 'https://graph.microsoft.com/.default';

    public function token(TransportProfile $profile, bool $forceRefresh = false): string
    {
        $key = $this->cacheKey($profile);
        if (! $forceRefresh) {
            $cached = Cache::get($key);
            if (is_string($cached)) {
                try {
                    return Crypt::decryptString($cached);
                } catch (Throwable) {
                    Cache::forget($key);
                }
            }
        }

        [$token, $expiresIn] = $this->request($profile);
        Cache::put($key, Crypt::encryptString($token), max(60, $expiresIn - 300));

        return $token;
    }

    public function forget(TransportProfile $profile): void
    {
        Cache::forget($this->cacheKey($profile));
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function request(TransportProfile $profile): array
    {
        $tenant = (string) $profile->setting('tenant_id', '');
        $clientId = (string) $profile->setting('client_id', '');
        if (! preg_match('/^[A-Za-z0-9.\-]{3,128}$/', $tenant) || $clientId === '') {
            throw TransportException::permanent('Graph: tenant ID or client ID missing/invalid', errorCode: 'configuration');
        }
        $endpoint = rtrim((string) config('ogm.notifications.graph.authority'), '/').'/'.rawurlencode($tenant).'/oauth2/v2.0/token';
        $form = ['client_id' => $clientId, 'scope' => self::SCOPE, 'grant_type' => 'client_credentials'];
        if ($profile->setting('auth', 'secret') === 'certificate') {
            $form['client_assertion_type'] = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';
            $form['client_assertion'] = $this->assertion($profile, $endpoint, $clientId);
        } else {
            $secret = (string) $profile->setting('client_secret', '');
            if ($secret === '') {
                throw TransportException::permanent('Graph: client secret missing', errorCode: 'configuration');
            }
            $form['client_secret'] = $secret;
        }

        try {
            $response = Http::asForm()->acceptJson()->timeout((int) config('ogm.notifications.graph.timeout_seconds', 30))
                ->connectTimeout(10)->post($endpoint, $form);
        } catch (ConnectionException $e) {
            throw TransportException::retryable('Graph token endpoint not reachable: '.$e->getMessage(), $e);
        }

        $requestId = $response->header('x-ms-request-id') ?: null;
        if ($response->successful() && is_string($response->json('access_token'))) {
            return [(string) $response->json('access_token'), (int) $response->json('expires_in', 3600)];
        }

        $error = (string) $response->json('error', 'http_'.$response->status());
        $description = Str::before((string) $response->json('error_description', ''), "\r");
        $aadsts = preg_match('/AADSTS\d+/', $description, $m) ? $m[0] : null;
        $diagnostics = ['error' => $error, 'aadsts' => $aadsts, 'http_status' => $response->status()];
        if ($response->status() === 429 || $response->serverError()) {
            throw TransportException::retryable('Graph token request failed: '.$error, null, $diagnostics,
                self::retryAfter($response->header('Retry-After')), $response->status(), $requestId);
        }

        // invalid_client (wrong secret/certificate), unauthorized_client, invalid_request (tenant) ...
        throw TransportException::permanent('Graph authentication failed: '.$error.($aadsts ? ' ('.$aadsts.')' : ''),
            null, $diagnostics, $response->status(), $requestId, 'authentication');
    }

    /**
     * RS256 client assertion (RFC 7523) signed with the certificate's private key.
     */
    private function assertion(TransportProfile $profile, string $audience, string $clientId): string
    {
        $certificate = (string) $profile->setting('certificate', '');
        $privateKey = (string) $profile->setting('private_key', '');
        $cert = @openssl_x509_read($certificate);
        $key = @openssl_pkey_get_private($privateKey, (string) $profile->setting('certificate_password', ''));
        if ($cert === false || $key === false) {
            throw TransportException::permanent('Graph: certificate or private key invalid', errorCode: 'configuration');
        }
        $sha1 = (string) openssl_x509_fingerprint($cert, 'sha1', true);
        $sha256 = (string) openssl_x509_fingerprint($cert, 'sha256', true);
        $now = time();
        $header = ['alg' => 'RS256', 'typ' => 'JWT', 'x5t' => self::b64($sha1), 'x5t#S256' => self::b64($sha256)];
        $claims = [
            'aud' => $audience, 'iss' => $clientId, 'sub' => $clientId, 'jti' => (string) Str::uuid(),
            'nbf' => $now - 60, 'iat' => $now, 'exp' => $now + 600,
        ];
        $input = self::b64((string) json_encode($header)).'.'.self::b64((string) json_encode($claims));
        if (! openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw TransportException::permanent('Graph: signing the client assertion failed', errorCode: 'configuration');
        }

        return $input.'.'.self::b64($signature);
    }

    private function cacheKey(TransportProfile $profile): string
    {
        // Changing tenant, client or credentials invalidates the cached token.
        $fingerprint = hash('sha256', implode('|', [
            $profile->setting('tenant_id'), $profile->setting('client_id'), $profile->setting('auth'),
            $profile->setting('client_secret'), $profile->setting('certificate'),
        ]));

        return 'ogm:graph:token:'.$profile->id.':'.substr($fingerprint, 0, 16);
    }

    public static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function retryAfter(?string $header): ?int
    {
        if ($header === null || $header === '') {
            return null;
        }
        if (ctype_digit($header)) {
            return min(3600, (int) $header);
        }
        $at = strtotime($header);

        return $at !== false ? max(1, min(3600, $at - time())) : null;
    }
}
