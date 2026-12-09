<?php

namespace App\Http\Controllers\Web;

use App\Models\Customer;
use App\Models\Site;
use App\Models\User;
use App\Models\UserScope;
use App\Services\AuditLogger;
use App\Support\Roles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * User management. Administrators manage users within their customers and cannot grant
 * roles above their own (no privilege escalation).
 */
class UserController extends WebController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->requirePermission($request, 'users.manage');

        return view('users.index', ['users' => $this->manageableUsers($request)->with(['roles', 'scopes.customer', 'scopes.site'])->orderBy('name')->get()]);
    }

    public function create(Request $request): View
    {
        $this->requirePermission($request, 'users.manage');

        return view('users.form', $this->formData($request, new User(['is_active' => true, 'locale' => 'de'])));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->requirePermission($request, 'users.manage');
        $data = $this->validated($request);
        $user = DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'], 'email' => $data['email'], 'locale' => $data['locale'],
                'timezone' => $data['timezone'] ?? null, 'is_active' => $data['is_active'],
                'password' => Hash::make($data['password'] ?? bin2hex(random_bytes(24))),
            ]);
            $user->syncRoles([$data['role']]);
            $this->syncScopes($user, $data['scopes']);

            return $user;
        });
        if (empty($data['password'])) {
            Password::sendResetLink(['email' => $user->email]);
        }
        $this->audit->log('user.created', $user, ['email' => $user->email, 'role' => $data['role'], 'scopes' => $data['scopes']]);

        return redirect()->route('users.index')->with('status', __('ui.saved'));
    }

    public function edit(Request $request, User $user): View
    {
        $this->requirePermission($request, 'users.manage');
        $this->requireManageable($request, $user);

        return view('users.form', $this->formData($request, $user));
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $this->requirePermission($request, 'users.manage');
        $this->requireManageable($request, $user);
        $data = $this->validated($request, $user);
        DB::transaction(function () use ($user, $data) {
            $user->fill(['name' => $data['name'], 'email' => $data['email'], 'locale' => $data['locale'], 'timezone' => $data['timezone'] ?? null, 'is_active' => $data['is_active']]);
            if (! empty($data['password'])) {
                $user->password = Hash::make($data['password']);
            }
            $user->save();
            $user->syncRoles([$data['role']]);
            $this->syncScopes($user, $data['scopes']);
        });
        $this->audit->log('user.updated', $user, ['role' => $data['role'], 'scopes' => $data['scopes'], 'is_active' => $data['is_active']]);

        return redirect()->route('users.index')->with('status', __('ui.saved'));
    }

    public function toggle(Request $request, User $user): RedirectResponse
    {
        $this->requirePermission($request, 'users.manage');
        $this->requireManageable($request, $user);
        abort_if($user->id === $this->user($request)->id, 422, 'Cannot deactivate yourself');
        $user->forceFill(['is_active' => ! $user->is_active])->save();
        if (! $user->is_active) {
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        $this->audit->log($user->is_active ? 'user.activated' : 'user.deactivated', $user);

        return back()->with('status', __('ui.saved'));
    }

    private function manageableUsers(Request $request)
    {
        $actor = $this->user($request);
        $scope = $actor->tenantScope();
        if ($scope->unrestricted) {
            return User::query();
        }

        // Users whose scopes are fully inside the actor's customers and who are not super admins.
        return User::query()->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', [Roles::SUPER_ADMIN, Roles::ADMIN]))
            ->whereHas('scopes', fn ($q) => $q->whereIn('customer_id', $scope->customerIds ?: [0]))
            ->whereDoesntHave('scopes', fn ($q) => $q->whereNotIn('customer_id', $scope->customerIds ?: [0]));
    }

    private function requireManageable(Request $request, User $user): void
    {
        abort_unless($this->manageableUsers($request)->whereKey($user->id)->exists(), 404);
    }

    /**
     * @return array<string,mixed>
     */
    private function formData(Request $request, User $user): array
    {
        $actor = $this->user($request);

        return [
            'user' => $user,
            'roles' => Roles::assignableBy($actor),
            'customers' => Customer::query()->visibleTo($actor)->orderBy('name')->get(),
            'sites' => Site::query()->visibleTo($actor)->with('customer')->orderBy('name')->get(),
            'selectedScopes' => $user->exists ? $user->scopes->map(fn ($s) => $s->site_id ? 's:'.$s->site_id : 'c:'.$s->customer_id)->all() : [],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function validated(Request $request, ?User $user = null): array
    {
        $actor = $this->user($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user?->id)],
            'password' => ['nullable', 'confirmed', \Illuminate\Validation\Rules\Password::defaults()],
            'role' => ['required', Rule::in(Roles::assignableBy($actor))],
            'locale' => ['required', Rule::in(['de', 'en'])],
            'timezone' => ['nullable', 'timezone:all'],
            'scopes' => ['nullable', 'array'],
            'scopes.*' => ['string', 'regex:/^[cs]:\d+$/'],
        ]);
        $data['is_active'] = $request->boolean('is_active');
        $scope = $actor->tenantScope();
        $parsed = [];
        foreach ($data['scopes'] ?? [] as $entry) {
            [$type, $id] = explode(':', $entry);
            if ($type === 'c') {
                abort_unless($scope->allowsCustomer((int) $id), 403);
                $parsed[] = ['customer_id' => (int) $id, 'site_id' => null];
            } else {
                $site = Site::findOrFail((int) $id);
                abort_unless($scope->allowsCustomer((int) $site->customer_id), 403);
                $parsed[] = ['customer_id' => (int) $site->customer_id, 'site_id' => (int) $site->id];
            }
        }
        if ($data['role'] !== Roles::SUPER_ADMIN && $parsed === []) {
            throw ValidationException::withMessages(['scopes' => __('users.scope_required')]);
        }
        $data['scopes'] = $parsed;

        return $data;
    }

    /**
     * @param  list<array{customer_id:int, site_id:?int}>  $scopes
     */
    private function syncScopes(User $user, array $scopes): void
    {
        UserScope::query()->where('user_id', $user->id)->delete();
        foreach ($scopes as $scope) {
            UserScope::create(['user_id' => $user->id] + $scope);
        }
        $user->flushTenantScope();
    }
}
