<?php

namespace App\Services\Notifications\Transport;

/**
 * Transport-independent message. Recipients are validated, de-duplicated addresses.
 */
final class OutgoingMessage
{
    /**
     * @param  list<string>  $to
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     * @param  list<array{name: string, mime: string, content: string}>  $attachments
     * @param  array<string, mixed>  $data  structured payload for webhooks
     */
    public function __construct(
        public readonly string $subject,
        public readonly string $html,
        public readonly string $text,
        public readonly array $to = [],
        public readonly array $cc = [],
        public readonly array $bcc = [],
        public readonly ?string $replyTo = null,
        public readonly array $attachments = [],
        public readonly array $data = [],
        public readonly string $kind = 'notice',
        public readonly ?string $reference = null,
    ) {}

    /**
     * @return list<string>
     */
    public function allRecipients(): array
    {
        return array_values(array_merge($this->to, $this->cc, $this->bcc));
    }

    public function attachmentBytes(): int
    {
        return array_sum(array_map(fn (array $a) => strlen($a['content']), $this->attachments));
    }

    /**
     * Single line, no control characters (header injection protection).
     */
    public static function cleanHeader(string $value, int $max = 250): string
    {
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);

        return mb_substr(trim((string) preg_replace('/\s{2,}/u', ' ', $value)), 0, $max);
    }
}
