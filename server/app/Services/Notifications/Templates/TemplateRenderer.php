<?php

namespace App\Services\Notifications\Templates;

use App\Services\Notifications\Transport\OutgoingMessage;

/**
 * Renders subject, HTML (inside the fixed responsive layout) and plain text.
 */
class TemplateRenderer
{
    public function __construct(
        private readonly TemplateEngine $engine,
        private readonly TemplateRepository $repository,
    ) {}

    /**
     * @param  array{subject: string, html: string, text: string}  $template
     * @param  array<string, mixed>  $data
     * @return array{subject: string, html: string, text: string, unknown: list<string>}
     */
    public function render(array $template, array $data): array
    {
        $subject = OutgoingMessage::cleanHeader($this->engine->render($template['subject'], $data, false));
        $unknown = $this->engine->unknownPlaceholders();
        $content = $this->engine->render($template['html'], $data, true);
        $unknown = array_merge($unknown, $this->engine->unknownPlaceholders());
        $text = $this->engine->render($template['text'], $data, false);
        $unknown = array_merge($unknown, $this->engine->unknownPlaceholders());

        $layout = $this->engine->render($this->repository->layout(), $data + ['subject' => $subject], true);
        $html = str_replace('%%CONTENT%%', $content, $layout);

        return [
            'subject' => $subject,
            'html' => $html,
            'text' => trim((string) preg_replace("/\n{3,}/", "\n\n", $text))."\n",
            'unknown' => array_values(array_unique($unknown)),
        ];
    }
}
