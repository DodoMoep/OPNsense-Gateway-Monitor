<?php

namespace App\Http\Middleware;

use App\Services\Collectors\CollectorTokens;
use App\Support\ApiErrors;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Collector authentication (separate from user API tokens): Bearer access token.
 */
class AuthenticateCollector
{
    public function __construct(private readonly CollectorTokens $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        $credential = $token !== '' ? $this->tokens->find($token, CollectorTokens::TYPE_ACCESS) : null;
        if ($credential === null) {
            return ApiErrors::response(401, 'unauthenticated', 'Invalid or revoked collector token.');
        }
        $collector = $credential->collector;
        if ($collector === null || in_array($collector->status, ['disabled', 'revoked'], true)) {
            return ApiErrors::response(403, 'collector_disabled', 'Collector is disabled or revoked.');
        }
        $this->tokens->markUsed($credential);
        $request->attributes->set('collector', $collector);

        return $next($request);
    }
}
