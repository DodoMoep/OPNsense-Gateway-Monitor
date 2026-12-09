<?php

namespace App\Http\Controllers\Web\Notifications;

use App\Http\Controllers\Web\WebController;
use App\Models\NotificationRecipient;
use App\Models\NotificationRecipientAssignment;
use App\Models\NotificationRecipientGroup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Shared helpers of the notification administration (tenant checks, recipient assignments).
 */
abstract class NotificationAreaController extends WebController
{
    /**
     * Customer of a new/edited object: global (null) only for unrestricted users.
     */
    protected function ownerCustomer(Request $request, mixed $customerId): ?int
    {
        $scope = $this->user($request)->tenantScope();
        if ($customerId === null || $customerId === '') {
            abort_unless($scope->unrestricted, 403, __('Only administrators without customer restriction may create global objects.'));

            return null;
        }
        $this->requireTenant($request, (int) $customerId);

        return (int) $customerId;
    }

    protected function unrestricted(Request $request): bool
    {
        return $this->user($request)->tenantScope()->unrestricted;
    }

    /**
     * Replaces the To/CC/BCC assignments of a rule step or report schedule.
     * Only recipients/groups of the same customer or global ones (unrestricted users) are kept.
     *
     * @param  array<string, mixed>  $input  ['to' => ['r:1', 'g:2'], 'cc' => [...], 'bcc' => [...]]
     */
    protected function syncAssignments(Request $request, string $type, int $id, int $step, ?int $customerId, array $input): void
    {
        $user = $this->user($request);
        $recipientIds = NotificationRecipient::query()->visibleTo($user)
            ->where(fn ($q) => $q->whereNull('customer_id')->orWhere('customer_id', $customerId))->pluck('id')->all();
        $groupIds = NotificationRecipientGroup::query()->visibleTo($user)
            ->where(fn ($q) => $q->whereNull('customer_id')->orWhere('customer_id', $customerId))->pluck('id')->all();

        DB::transaction(function () use ($type, $id, $step, $input, $recipientIds, $groupIds) {
            NotificationRecipientAssignment::query()->where('assignable_type', $type)->where('assignable_id', $id)->where('step', $step)->delete();
            foreach (NotificationRecipientAssignment::FIELDS as $field) {
                foreach ((array) ($input[$field] ?? []) as $token) {
                    [$kind, $value] = array_pad(explode(':', (string) $token, 2), 2, '');
                    $value = (int) $value;
                    if ($kind === 'r' && in_array($value, $recipientIds, true)) {
                        NotificationRecipientAssignment::create(['assignable_type' => $type, 'assignable_id' => $id, 'step' => $step, 'field' => $field, 'notification_recipient_id' => $value]);
                    } elseif ($kind === 'g' && in_array($value, $groupIds, true)) {
                        NotificationRecipientAssignment::create(['assignable_type' => $type, 'assignable_id' => $id, 'step' => $step, 'field' => $field, 'notification_recipient_group_id' => $value]);
                    }
                }
            }
        });
    }

    /**
     * Current assignments as form tokens per step and field.
     *
     * @return array<int, array<string, list<string>>>
     */
    protected function assignmentTokens(string $type, ?int $id): array
    {
        $result = [];
        if ($id === null) {
            return $result;
        }
        foreach (NotificationRecipientAssignment::query()->where('assignable_type', $type)->where('assignable_id', $id)->get() as $a) {
            $token = $a->notification_recipient_id ? 'r:'.$a->notification_recipient_id : 'g:'.$a->notification_recipient_group_id;
            $result[(int) $a->step][$a->field][] = $token;
        }

        return $result;
    }

    /**
     * Options for recipient selects: recipients and groups visible to the user.
     *
     * @return list<array{value: string, label: string, customer_id: int|null}>
     */
    protected function recipientOptions(Request $request): array
    {
        $user = $this->user($request);
        $options = [];
        foreach (NotificationRecipientGroup::query()->visibleTo($user)->with('customer')->orderBy('name')->get() as $g) {
            $options[] = ['value' => 'g:'.$g->id, 'label' => '👥 '.$g->name.($g->customer ? ' ('.$g->customer->name.')' : ' ('.__('global').')'), 'customer_id' => $g->customer_id];
        }
        foreach (NotificationRecipient::query()->visibleTo($user)->with('customer')->orderBy('name')->get() as $r) {
            $options[] = ['value' => 'r:'.$r->id, 'label' => $r->name.' <'.$r->email.'>'.($r->customer ? ' ('.$r->customer->name.')' : ' ('.__('global').')'), 'customer_id' => $r->customer_id];
        }

        return $options;
    }
}
