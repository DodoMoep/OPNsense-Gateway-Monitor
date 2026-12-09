<?php

namespace App\Services\Notifications;

use App\Models\NotificationRecipient;
use App\Models\NotificationRecipientAssignment;

/**
 * Expands To/CC/BCC assignments (recipients and groups) into address lists, enforcing tenant
 * boundaries: only global (internal) recipients and recipients of the incident's customer
 * receive messages; site-bound recipients only for their site. Addresses are de-duplicated
 * (To beats CC beats BCC) and grouped by language.
 */
class RecipientResolver
{
    /**
     * @return array<string, array{to: list<string>, cc: list<string>, bcc: list<string>, timezone: ?string}> locale => lists
     */
    public function resolve(string $type, int $assignableId, int $step, ?int $customerId, ?int $siteId, ?string $forcedLocale = null): array
    {
        $assignments = NotificationRecipientAssignment::query()
            ->where('assignable_type', $type)->where('assignable_id', $assignableId)->where('step', $step)
            ->with(['recipient', 'group.members'])->get();

        /** @var array<string, array{field: string, recipient: NotificationRecipient}> $byAddress */
        $byAddress = [];
        $rank = ['to' => 0, 'cc' => 1, 'bcc' => 2];
        foreach ($assignments as $assignment) {
            $field = in_array($assignment->field, NotificationRecipientAssignment::FIELDS, true) ? $assignment->field : 'to';
            $recipients = $assignment->recipient !== null ? [$assignment->recipient] : ($assignment->group?->members->all() ?? []);
            if ($assignment->group !== null && ! $this->allowed($assignment->group->customer_id, null, $customerId, $siteId)) {
                continue; // foreign group (defensive: forms prevent this)
            }
            foreach ($recipients as $recipient) {
                if (! $recipient->is_enabled || ! $this->allowed($recipient->customer_id, $recipient->site_id, $customerId, $siteId)) {
                    continue;
                }
                $address = strtolower(trim((string) $recipient->email));
                if (! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                if (! isset($byAddress[$address]) || $rank[$field] < $rank[$byAddress[$address]['field']]) {
                    $byAddress[$address] = ['field' => $field, 'recipient' => $recipient];
                }
            }
        }

        $result = [];
        foreach ($byAddress as $address => $entry) {
            $locale = $forcedLocale ?: ($entry['recipient']->locale ?: 'de');
            $result[$locale] ??= ['to' => [], 'cc' => [], 'bcc' => [], 'timezone' => $entry['recipient']->timezone];
            $result[$locale][$entry['field']][] = $address;
        }
        foreach ($result as $locale => $lists) {
            // A message needs a To recipient: promote CC/BCC-only lists to To (BCC stays hidden).
            if ($lists['to'] === [] && $lists['cc'] !== []) {
                $result[$locale]['to'] = $lists['cc'];
                $result[$locale]['cc'] = [];
            }
        }

        return $result;
    }

    private function allowed(mixed $recipientCustomer, mixed $recipientSite, ?int $customerId, ?int $siteId): bool
    {
        if ($recipientCustomer !== null && (int) $recipientCustomer !== (int) $customerId) {
            return false;
        }

        return $recipientSite === null || (int) $recipientSite === (int) $siteId;
    }
}
