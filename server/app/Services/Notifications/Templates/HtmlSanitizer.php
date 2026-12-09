<?php

namespace App\Services\Notifications\Templates;

/**
 * Removes active content from user-edited template HTML: script/iframe/object/embed/form/
 * base/meta/link elements, event handler attributes and javascript:/vbscript:/data: URLs
 * (except data:image). Works on the template source (no DOM round trip) so that template
 * blocks between table rows stay where they are. Previews are additionally rendered in a
 * sandboxed iframe without scripts.
 */
class HtmlSanitizer
{
    private const BLOCKED_ELEMENTS = 'script|iframe|frame|frameset|object|embed|applet|form|base|meta|link|svg|math|template|noscript';

    public function clean(string $html): string
    {
        $previous = null;
        // Repeat until stable (nested/obfuscated constructs).
        for ($i = 0; $i < 5 && $previous !== $html; $i++) {
            $previous = $html;
            $html = (string) preg_replace('#<('.self::BLOCKED_ELEMENTS.')\b[^>]*>.*?</\1\s*>#is', '', $html);
            $html = (string) preg_replace('#</?('.self::BLOCKED_ELEMENTS.')\b[^>]*>#is', '', $html);
            $html = (string) preg_replace('#\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $html);
            $html = (string) preg_replace_callback('#\s(href|src|action|formaction|background|xlink:href)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))#i', function (array $m) {
                $value = html_entity_decode(($m[3] ?? '').($m[4] ?? '').($m[5] ?? ''), ENT_QUOTES | ENT_HTML5);
                $normalized = strtolower((string) preg_replace('/[\s\x00-\x1F]+/', '', $value));
                if (preg_match('/^(javascript|vbscript|livescript):/', $normalized) === 1
                    || (str_starts_with($normalized, 'data:') && ! preg_match('#^data:image/(png|jpe?g|gif);#', $normalized))) {
                    return ' '.$m[1].'="#"';
                }

                return $m[0];
            }, $html);
            $html = (string) preg_replace('#expression\s*\(#i', '(', $html);
        }

        return $html;
    }
}
