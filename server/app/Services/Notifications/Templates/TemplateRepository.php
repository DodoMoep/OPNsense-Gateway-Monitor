<?php

namespace App\Services\Notifications\Templates;

use App\Models\NotificationTemplate;

/**
 * Resolution order for a message kind and language:
 *   customer + set → global + set → customer + "default" → global + "default" → built-in default.
 * The other language is used as a last resort before the built-in default of the same language.
 */
class TemplateRepository
{
    /** @var array<string, array<string, array{subject: string, html: string, text: string}>>|null */
    private static ?array $defaults = null;

    /**
     * @return array{subject: string, html: string, text: string, source: string, template_id: int|null, version: int|null}
     */
    public function resolve(?int $customerId, ?string $set, string $key, string $locale): array
    {
        $locale = in_array($locale, NotificationTemplate::LOCALES, true) ? $locale : 'de';
        $sets = array_values(array_unique(array_filter([$set, 'default'])));
        $customers = $customerId !== null ? [$customerId, null] : [null];
        foreach ($sets as $setName) {
            foreach ($customers as $customer) {
                $template = NotificationTemplate::query()->where('is_active', true)->where('template_key', $key)
                    ->where('locale', $locale)->where('set_name', $setName)
                    ->when($customer === null, fn ($q) => $q->whereNull('customer_id'), fn ($q) => $q->where('customer_id', $customer))
                    ->orderByDesc('id')->first();
                if ($template !== null) {
                    return [
                        'subject' => $template->subject, 'html' => $template->body_html, 'text' => $template->body_text,
                        'source' => ($customer === null ? 'global' : 'customer').':'.$setName,
                        'template_id' => $template->id, 'version' => $template->version,
                    ];
                }
            }
        }

        return $this->default($key, $locale) + ['source' => 'default', 'template_id' => null, 'version' => null];
    }

    /**
     * @return array{subject: string, html: string, text: string}
     */
    public function default(string $key, string $locale): array
    {
        self::$defaults ??= require resource_path('notification-templates/defaults.php');
        $set = self::$defaults[$locale] ?? self::$defaults['de'];
        if (! isset($set[$key])) {
            throw new TemplateException('no default template for '.$key);
        }

        return $set[$key];
    }

    public function layout(): string
    {
        return (string) file_get_contents(resource_path('notification-templates/layout.html'));
    }
}
