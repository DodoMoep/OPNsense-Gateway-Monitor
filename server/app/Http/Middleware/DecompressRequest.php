<?php

namespace App\Http\Middleware;

use App\Support\ApiErrors;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accepts gzip compressed JSON bodies from collectors, with a decompressed size limit
 * (protection against compression bombs).
 */
class DecompressRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        if (strtolower((string) $request->header('Content-Encoding')) !== 'gzip') {
            return $next($request);
        }
        $limit = (int) config('ogm.collector.max_batch_bytes');
        $decoded = @gzdecode($request->getContent(), $limit + 1);
        if ($decoded === false) {
            return ApiErrors::response(400, 'invalid_encoding', 'Body is not valid gzip.');
        }
        if (strlen($decoded) > $limit) {
            return ApiErrors::response(413, 'payload_too_large', 'Decompressed body exceeds the limit.');
        }
        $data = json_decode($decoded, true);
        if (! is_array($data)) {
            return ApiErrors::response(400, 'invalid_json', 'Body is not valid JSON.');
        }
        $request->headers->remove('Content-Encoding');
        $request->json()->replace($data);
        $request->request->replace($data);

        return $next($request);
    }
}
