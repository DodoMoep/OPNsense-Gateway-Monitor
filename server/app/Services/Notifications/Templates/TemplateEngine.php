<?php

namespace App\Services\Notifications\Templates;

use Stringable;

/**
 * Restricted template language (no PHP, Blade, functions, includes or shell):
 *
 *   {{ path.to.value }}                      value (HTML-escaped in HTML mode)
 *   {{#if path}} … {{else}} … {{/if}}        condition (non-empty / true / non-zero)
 *   {{#unless path}} … {{else}} … {{/unless}} negated condition
 *   {{#each path}} … {{name}} {{this}} {{@index}} … {{/each}}   loop over a list
 *
 * Inside loops, names resolve against the current item first, then against outer scopes.
 * Unknown placeholders render as empty string and are collected for the preview.
 */
class TemplateEngine
{
    public const MAX_LENGTH = 200_000;

    public const MAX_DEPTH = 16;

    public const MAX_ITERATIONS = 5000;

    /** @var list<string> */
    private array $unknown = [];

    private int $iterations = 0;

    /** @var list<array{type: string, value: string}> */
    private array $tokens = [];

    private int $pos = 0;

    /**
     * @param  array<string, mixed>  $data
     */
    public function render(string $template, array $data, bool $html): string
    {
        $this->unknown = [];
        $this->iterations = 0;
        $nodes = $this->parse($template);

        return $this->evaluate($nodes, [$data], $html);
    }

    /**
     * Placeholders that could not be resolved during the last render.
     *
     * @return list<string>
     */
    public function unknownPlaceholders(): array
    {
        return array_values(array_unique($this->unknown));
    }

    /**
     * Syntax check without data.
     */
    public function validate(string $template): void
    {
        $this->parse($template);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parse(string $template): array
    {
        if (strlen($template) > self::MAX_LENGTH) {
            throw new TemplateException('template too large');
        }
        $this->tokens = $this->tokenize($template);
        $this->pos = 0;
        $nodes = $this->parseNodes(0);
        if ($this->pos < count($this->tokens)) {
            throw new TemplateException('unexpected {{'.$this->tokens[$this->pos]['value'].'}}');
        }

        return $nodes;
    }

    /**
     * @return list<array{type: string, value: string}>
     */
    private function tokenize(string $template): array
    {
        $tokens = [];
        $offset = 0;
        while (preg_match('/\{\{(.*?)\}\}/s', $template, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $full = $m[0][0];
            $position = $m[0][1];
            if ($position > $offset) {
                $tokens[] = ['type' => 'text', 'value' => substr($template, $offset, $position - $offset)];
            }
            $tokens[] = ['type' => 'tag', 'value' => trim($m[1][0])];
            $offset = $position + strlen($full);
        }
        if ($offset < strlen($template)) {
            $tokens[] = ['type' => 'text', 'value' => substr($template, $offset)];
        }

        return $tokens;
    }

    /**
     * Parses until the end or a block terminator ({{else}}, {{/…}}), which is left unconsumed.
     *
     * @return list<array<string, mixed>>
     */
    private function parseNodes(int $depth): array
    {
        $nodes = [];
        while ($this->pos < count($this->tokens)) {
            $token = $this->tokens[$this->pos];
            if ($token['type'] === 'text') {
                $nodes[] = ['type' => 'text', 'value' => $token['value']];
                $this->pos++;

                continue;
            }
            $tag = $token['value'];
            if ($tag === 'else' || str_starts_with($tag, '/')) {
                return $nodes;
            }
            $this->pos++;
            if (preg_match('/^#(if|unless|each)\s+([A-Za-z0-9_.@]+)$/', $tag, $m) === 1) {
                if ($depth >= self::MAX_DEPTH) {
                    throw new TemplateException('nesting too deep');
                }
                [$children, $else] = $this->parseBlock($m[1], $depth + 1);
                $nodes[] = ['type' => $m[1], 'path' => $m[2], 'children' => $children, 'else' => $else];

                continue;
            }
            if (preg_match('/^[A-Za-z0-9_.@]+$/', $tag) !== 1) {
                throw new TemplateException('invalid placeholder {{'.mb_substr($tag, 0, 40).'}}');
            }
            $nodes[] = ['type' => 'var', 'path' => $tag];
        }

        return $nodes;
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function parseBlock(string $type, int $depth): array
    {
        $children = $this->parseNodes($depth);
        $else = [];
        $token = $this->tokens[$this->pos] ?? null;
        if ($token !== null && $token['value'] === 'else') {
            if ($type === 'each') {
                throw new TemplateException('{{else}} is not allowed in {{#each}}');
            }
            $this->pos++;
            $else = $this->parseNodes($depth);
            $token = $this->tokens[$this->pos] ?? null;
        }
        if ($token === null) {
            throw new TemplateException('unclosed {{#'.$type.'}}');
        }
        if ($token['value'] !== '/'.$type) {
            throw new TemplateException('unexpected {{'.$token['value'].'}} (expected {{/'.$type.'}})');
        }
        $this->pos++;

        return [$children, $else];
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  list<mixed>  $scopes  innermost scope last
     */
    private function evaluate(array $nodes, array $scopes, bool $html): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if ($node['type'] === 'text') {
                $out .= $node['value'];
            } elseif ($node['type'] === 'var') {
                $string = $this->stringify($this->lookup($node['path'], $scopes));
                $out .= $html ? htmlspecialchars($string, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $string;
            } elseif ($node['type'] === 'each') {
                $list = $this->lookup($node['path'], $scopes);
                if (! is_array($list)) {
                    continue;
                }
                $index = 0;
                foreach ($list as $item) {
                    if (++$this->iterations > self::MAX_ITERATIONS) {
                        throw new TemplateException('too many loop iterations');
                    }
                    $index++;
                    $scope = is_array($item) ? $item + ['this' => $item, '@index' => $index] : ['this' => $item, '@index' => $index];
                    $out .= $this->evaluate($node['children'], [...$scopes, $scope], $html);
                }
            } else {
                $truthy = $this->truthy($this->lookup($node['path'], $scopes, false));
                $branch = ($node['type'] === 'if') === $truthy ? $node['children'] : $node['else'];
                $out .= $this->evaluate($branch, $scopes, $html);
            }
        }

        return $out;
    }

    /**
     * @param  list<mixed>  $scopes
     */
    private function lookup(string $path, array $scopes, bool $track = true): mixed
    {
        $segments = explode('.', $path);
        for ($i = count($scopes) - 1; $i >= 0; $i--) {
            $value = $scopes[$i];
            $found = true;
            foreach ($segments as $segment) {
                if (is_array($value) && array_key_exists($segment, $value)) {
                    $value = $value[$segment];
                } else {
                    $found = false;
                    break;
                }
            }
            if ($found) {
                return $value;
            }
        }
        if ($track) {
            $this->unknown[] = $path;
        }

        return null;
    }

    private function truthy(mixed $value): bool
    {
        return match (true) {
            is_array($value) => $value !== [],
            is_string($value) => trim($value) !== '' && $value !== '0',
            default => (bool) $value,
        };
    }

    private function stringify(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? '✓' : '–',
            is_scalar($value) => (string) $value,
            $value instanceof Stringable => (string) $value,
            default => '',
        };
    }
}
