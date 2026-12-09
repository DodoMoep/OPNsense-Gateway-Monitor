<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Users with 2FA enabled must pass the TOTP challenge once per session.
 */
class EnsureTwoFactorVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user !== null && $user->hasTwoFactorEnabled() && ! $request->session()->get('2fa_passed', false)) {
            return redirect()->route('two-factor.challenge');
        }

        return $next($request);
    }
}
