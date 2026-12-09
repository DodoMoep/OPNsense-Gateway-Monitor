<?php

namespace App\Http\Controllers\Web\Notifications;

use App\Models\NotificationRecipient;
use App\Models\NotificationRecipientGroup;
use App\Models\Site;
use App\Services\AuditLogger;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Recipients (no user account required) and freely defined recipient groups.
 */
class RecipientController extends NotificationAreaController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->requirePermission($request, 'recipients.view');
        $user = $this->user($request);

        return view('notifications.recipients.index', [
            'recipients' => NotificationRecipient::query()->visibleTo($user)->with(['customer', 'site', 'groups'])->orderBy('name')->get(),
            'groups' => NotificationRecipientGroup::query()->visibleTo($user)->with(['customer', 'members'])->orderBy('name')->get(),
            'customers' => $this->customers($request),
            'sites' => $this->sites($request),
            'canManage' => $user->can('recipients.manage'),
            'unrestricted' => $this->unrestricted($request),
            'timezones' => DateTimeZone::listIdentifiers(),
        ]);
    }

    public function storeRecipient(Request $request): RedirectResponse
    {
        $this->requirePermission($request, 'recipients.manage');
        $recipient = new NotificationRecipient;
        $this->saveRecipient($request, $recipient);
        $this->audit->log('notification_recipient.created', $recipient, ['email' => $recipient->email]);

        return back()->with('status', __('ui.saved'));
    }

    public function updateRecipient(Request $request, NotificationRecipient $recipient): RedirectResponse
    {
        $this->requireVisible($request, $recipient);
        $this->requirePermission($request, 'recipients.manage');
        $this->saveRecipient($request, $recipient);
        $this->audit->log('notification_recipient.updated', $recipient, ['email' => $recipient->email]);

        return back()->with('status', __('ui.saved'));
    }

    public function destroyRecipient(Request $request, NotificationRecipient $recipient): RedirectResponse
    {
        $this->requireVisible($request, $recipient);
        $this->requirePermission($request, 'recipients.manage');
        $this->audit->log('notification_recipient.deleted', $recipient, ['email' => $recipient->email]);
        $recipient->delete();

        return back()->with('status', __('ui.deleted'));
    }

    public function storeGroup(Request $request): RedirectResponse
    {
        $this->requirePermission($request, 'recipients.manage');
        $group = new NotificationRecipientGroup;
        $this->saveGroup($request, $group);
        $this->audit->log('notification_group.created', $group, ['name' => $group->name]);

        return back()->with('status', __('ui.saved'));
    }

    public function updateGroup(Request $request, NotificationRecipientGroup $group): RedirectResponse
    {
        $this->requireVisible($request, $group);
        $this->requirePermission($request, 'recipients.manage');
        $this->saveGroup($request, $group);
        $this->audit->log('notification_group.updated', $group, ['name' => $group->name, 'members' => $group->members()->pluck('email')->all()]);

        return back()->with('status', __('ui.saved'));
    }

    public function destroyGroup(Request $request, NotificationRecipientGroup $group): RedirectResponse
    {
        $this->requireVisible($request, $group);
        $this->requirePermission($request, 'recipients.manage');
        $this->audit->log('notification_group.deleted', $group, ['name' => $group->name]);
        $group->delete();

        return back()->with('status', __('ui.deleted'));
    }

    private function saveRecipient(Request $request, NotificationRecipient $recipient): void
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'site_id' => ['nullable', 'integer', 'exists:sites,id'],
            'locale' => ['required', Rule::in(['de', 'en'])],
            'timezone' => ['nullable', 'timezone:all'],
            'is_enabled' => ['nullable', 'boolean'],
        ]);
        $customerId = $recipient->exists && ! $this->unrestricted($request)
            ? $recipient->customer_id
            : $this->ownerCustomer($request, $data['customer_id'] ?? null);
        $siteId = $data['site_id'] ?? null;
        if ($siteId !== null) {
            abort_if($customerId === null || ! Site::query()->whereKey($siteId)->where('customer_id', $customerId)->exists(), 422, __('Site does not belong to the customer.'));
        }
        $recipient->fill([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'customer_id' => $customerId,
            'site_id' => $siteId,
            'locale' => $data['locale'],
            'timezone' => $data['timezone'] ?? null,
            'is_enabled' => $request->boolean('is_enabled'),
        ])->save();
    }

    private function saveGroup(Request $request, NotificationRecipientGroup $group): void
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'members' => ['array'],
            'members.*' => ['integer'],
        ]);
        $customerId = $group->exists && ! $this->unrestricted($request)
            ? $group->customer_id
            : $this->ownerCustomer($request, $data['customer_id'] ?? null);
        $group->fill(['name' => $data['name'], 'description' => $data['description'] ?? null, 'customer_id' => $customerId])->save();

        // Members: same customer or global recipients only (tenant boundary).
        $allowed = NotificationRecipient::query()->visibleTo($this->user($request))
            ->whereIn('id', $data['members'] ?? [])
            ->where(fn ($q) => $q->whereNull('customer_id')->when($customerId !== null, fn ($q) => $q->orWhere('customer_id', $customerId)))
            ->pluck('id')->all();
        $group->members()->sync($allowed);
    }
}
