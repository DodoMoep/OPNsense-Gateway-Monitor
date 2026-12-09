<?php

namespace App\Http\Controllers\Web;

use App\Security\Totp;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProfileController extends WebController
{
    /** Token abilities a user may grant (subset of own permissions). */
    public const ABILITIES = ['read', 'monitoring:read', 'statistics:read'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function edit(Request $request): View
    {
        $user = $this->user($request);

        return view('profile.edit', [
            'user' => $user,
            'tokens' => $user->tokens()->orderByDesc('id')->get(),
            'pendingSecret' => $request->session()->get('2fa_pending_secret'),
            'recoveryCodes' => $request->session()->get('2fa_recovery_codes'),
            'newToken' => $request->session()->get('new_token'),
            'abilities' => self::ABILITIES,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'locale' => ['required', Rule::in(['de', 'en'])],
            'timezone' => ['nullable', 'timezone:all'],
            'theme' => ['required', Rule::in(['auto', 'light', 'dark'])],
        ]);
        $this->user($request)->fill($data)->save();

        return back()->with('status', __('ui.saved'));
    }

    public function password(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);
        $user = $this->user($request);
        $user->forceFill(['password' => Hash::make($data['password'])])->save();
        $this->audit->log('user.password_changed', $user);

        return back()->with('status', __('ui.saved'));
    }

    public function enableTwoFactor(Request $request): RedirectResponse
    {
        $request->session()->put('2fa_pending_secret', Totp::generateSecret());

        return back();
    }

    public function confirmTwoFactor(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $secret = $request->session()->get('2fa_pending_secret');
        if (! $secret || ! Totp::verify($secret, $data['code'])) {
            throw ValidationException::withMessages(['code' => __('auth.two_factor_invalid')]);
        }
        $codes = Totp::recoveryCodes();
        $user = $this->user($request);
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $codes,
            'two_factor_confirmed_at' => now(),
        ])->save();
        $request->session()->forget('2fa_pending_secret');
        $request->session()->put('2fa_passed', true);
        $request->session()->flash('2fa_recovery_codes', $codes);
        $this->audit->log('user.2fa_enabled', $user);

        return back()->with('status', __('profile.2fa_enabled'));
    }

    public function disableTwoFactor(Request $request): RedirectResponse
    {
        $request->validate(['current_password' => ['required', 'current_password']]);
        $user = $this->user($request);
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
        $this->audit->log('user.2fa_disabled', $user);

        return back()->with('status', __('profile.2fa_disabled'));
    }

    public function createToken(Request $request): RedirectResponse
    {
        $this->requirePermission($request, 'api.tokens');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => [Rule::in(self::ABILITIES)],
            'expires_days' => ['nullable', 'integer', 'min:1', 'max:730'],
        ]);
        $user = $this->user($request);
        $token = $user->createToken($data['name'], $data['abilities'], ! empty($data['expires_days']) ? now()->addDays((int) $data['expires_days']) : null);
        $this->audit->log('user.api_token_created', $user, ['name' => $data['name'], 'abilities' => $data['abilities']]);

        return back()->with('new_token', $token->plainTextToken);
    }

    public function deleteToken(Request $request, int $token): RedirectResponse
    {
        $user = $this->user($request);
        $user->tokens()->whereKey($token)->delete();
        $this->audit->log('user.api_token_deleted', $user, ['token_id' => $token]);

        return back()->with('status', __('ui.deleted'));
    }

    public function locale(Request $request): RedirectResponse
    {
        $locale = in_array($request->input('locale'), ['de', 'en'], true) ? $request->input('locale') : 'de';
        $request->session()->put('locale', $locale);
        if ($user = $request->user()) {
            $user->forceFill(['locale' => $locale])->save();
        }

        return back();
    }
}
