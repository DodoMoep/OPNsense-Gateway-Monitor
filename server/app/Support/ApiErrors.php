<?php

namespace App\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Uniform API error format: {"error": {"code": "...", "message": "...", "details": {...}}}.
 * Never includes stack traces or secrets.
 */
final class ApiErrors
{
    /**
     * @param  array<string,mixed>  $details
     */
    public static function response(int $status, string $code, string $message, array $details = []): JsonResponse
    {
        $body = ['error' => ['code' => $code, 'message' => $message]];
        if ($details !== []) {
            $body['error']['details'] = $details;
        }

        return new JsonResponse($body, $status);
    }

    public static function fromThrowable(Throwable $e): JsonResponse
    {
        return match (true) {
            $e instanceof ValidationException => self::response(422, 'validation_failed', 'The given data was invalid.', $e->errors()),
            $e instanceof AuthenticationException => self::response(401, 'unauthenticated', 'Authentication required.'),
            $e instanceof AuthorizationException => self::response(403, 'forbidden', 'Not allowed.'),
            $e instanceof ModelNotFoundException => self::response(404, 'not_found', 'Resource not found.'),
            $e instanceof ThrottleRequestsException => self::response(429, 'rate_limited', 'Too many requests.'),
            $e instanceof HttpExceptionInterface => self::response($e->getStatusCode(), $e->getStatusCode() === 404 ? 'not_found' : 'http_error', $e->getStatusCode() === 404 ? 'Resource not found.' : ($e->getMessage() ?: 'HTTP error')),
            default => self::response(500, 'server_error', 'Internal server error.'),
        };
    }
}
