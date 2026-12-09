<?php

namespace App\Http\Controllers\Web;

use App\Models\Customer;
use App\Services\AuditLogger;
use App\Support\Roles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CustomerController extends WebController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $customers = Customer::query()->visibleTo($this->user($request))
            ->withCount(['sites', 'firewalls', 'collectors'])->orderBy('name')->get();

        return view('customers.index', compact('customers'));
    }

    public function create(Request $request): View
    {
        abort_unless($this->user($request)->hasRole(Roles::SUPER_ADMIN), 403);

        return view('customers.form', ['customer' => new Customer(['status' => 'active', 'timezone' => 'Europe/Berlin', 'notifications_enabled' => true])]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($this->user($request)->hasRole(Roles::SUPER_ADMIN), 403);
        $customer = Customer::create($this->validated($request));
        $this->audit->log('customer.created', $customer, $customer->getAttributes());

        return redirect()->route('customers.show', $customer)->with('status', __('ui.saved'));
    }

    public function show(Request $request, Customer $customer): View
    {
        $this->requireVisible($request, $customer);
        $user = $this->user($request);
        $customer->load(['sites' => fn ($q) => $q->visibleTo($user)->withCount('firewalls')]);
        $firewalls = $customer->firewalls()->visibleTo($user)->with('site')->get();

        return view('customers.show', compact('customer', 'firewalls'));
    }

    public function edit(Request $request, Customer $customer): View
    {
        $this->requireVisible($request, $customer);
        $this->requirePermission($request, 'customers.manage');
        $this->requireTenant($request, $customer->id);

        return view('customers.form', compact('customer'));
    }

    public function update(Request $request, Customer $customer): RedirectResponse
    {
        $this->requireVisible($request, $customer);
        $this->requirePermission($request, 'customers.manage');
        $this->requireTenant($request, $customer->id);
        $customer->fill($this->validated($request, $customer));
        $this->audit->log('customer.updated', $customer, AuditLogger::diff($customer));
        $customer->save();

        return redirect()->route('customers.show', $customer)->with('status', __('ui.saved'));
    }

    public function destroy(Request $request, Customer $customer): RedirectResponse
    {
        abort_unless($this->user($request)->hasRole(Roles::SUPER_ADMIN), 403);
        $this->audit->log('customer.deleted', $customer, ['name' => $customer->name]);
        $customer->delete();

        return redirect()->route('customers.index')->with('status', __('ui.deleted'));
    }

    /**
     * @return array<string,mixed>
     */
    private function validated(Request $request, ?Customer $customer = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'customer_number' => ['required', 'string', 'max:64', Rule::unique('customers')->ignore($customer?->id)],
            'description' => ['nullable', 'string', 'max:2000'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:64'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'timezone' => ['required', 'timezone:all'],
            'notifications_enabled' => ['nullable', 'boolean'],
        ]);
        $data['notifications_enabled'] = $request->boolean('notifications_enabled');

        return $data;
    }
}
