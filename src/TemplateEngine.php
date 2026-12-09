<?php

declare(strict_types=1);

namespace Gemvc\Response\Html;

/**
 * Zero-dependency, XSS-safe template engine for GEMVC HTML responses.
 *
 * Supports:
 * - Auto-escaped output: `{{ user.name }}`, `{{ title ?? 'Untitled' }}`
 * - Raw trusted HTML output: `{!! html !!}`
 * - Comments: `{# ignored #}`
 * - Layout inheritance: `@extends('layouts/app')`, `@section('content')...@endsection`, `@section('title', 'Home')`, `@yield('content', 'Default')`
 * - Partials: `@include('partials/header')`, `@include('partials/card', ['title' => item.name])`
 * - Control flow: `@if(...)` / `@elseif(...)` / `@else` / `@endif`, `@foreach(items as item)` / `@foreach(items as key => item)` / `@endforeach`
 * - Isolated plain `.php` views (static closure scope with `$e` and `$js` escapers)
 *
 * Executes purely in PHP without `eval()` or temporary compiled files, making it safe
 * for read-only containers and long-lived OpenSwoole / FrankenPHP workers.
 */
final class TemplateEngine
{
    private const MAX_DEPTH = 32;

    private string $viewsPath;

    /** @var array<string, mixed> */
    private array $shared = [];

    /**
     * @param string $viewsPath Base directory containing template/view files (may be empty if only using `renderString()`)
     * @param array<string, mixed> $shared Global variables available to every rendered template
     */
    public function __construct(string $viewsPath = '', array $shared = [])
    {
        $this->viewsPath = rtrim($viewsPath, "/\\");
        $this->shared = $shared;
    }

    /**
     * @param array<string, mixed> $shared
     */
    public static function create(string $viewsPath = '', array $shared = []): self
    {
        return new self($viewsPath, $shared);
    }

    public function getViewsPath(): string
    {
        return $this->viewsPath;
    }

    /**
     * Register a global variable shared across all templates rendered by this engine.
     */
    public function share(string $key, mixed $value): self
    {
        $this->shared[$key] = $value;
        return $this;
    }

    /**
     * Register multiple global variables shared across all templates.
     *
     * @param array<string, mixed> $data
     */
    public function shareMany(array $data): self
    {
        foreach ($data as $key => $value) {
            $this->shared[$key] = $value;
        }
        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getShared(): array
    {
        return $this->shared;
    }

    /**
     * Render a template file from `$viewsPath`.
     *
     * Plain `.php` files (excluding `.html.php`) are rendered in an isolated PHP scope.
     * `.html`, `.html.php`, and `.tpl` files are rendered using the XSS-safe template syntax.
     *
     * @param array<string, mixed> $data
     */
    public function render(
        string $template,
        array $data = [],
        ?string $layout = null,
        string $layoutSection = 'content',
    ): string {
        $merged = array_merge($this->shared, $data);
        $file = $this->resolveTemplatePath($template);

        if (str_ends_with($file, '.php') && !str_ends_with($file, '.html.php')) {
            $rendered = $this->renderPhpFile($file, $merged);
            if ($layout !== null) {
                return $this->renderLayout($layout, $merged, [$layoutSection => $rendered], 1);
            }
            return $rendered;
        }

        $source = file_get_contents($file);
        if ($source === false) {
            throw new TemplateException("Failed to read template file: {$template}");
        }

        return $this->renderSource($source, $merged, $layout, $layoutSection, [], 0);
    }

    /**
     * Render an inline template string using the XSS-safe template syntax.
     *
     * @param array<string, mixed> $data
     */
    public function renderString(
        string $source,
        array $data = [],
        ?string $layout = null,
        string $layoutSection = 'content',
    ): string {
        $merged = array_merge($this->shared, $data);
        return $this->renderSource($source, $merged, $layout, $layoutSection, [], 0);
    }

    /**
     * Render a plain `.php` view file in an isolated static closure scope.
     *
     * Exposes `$e` (`HtmlEscaper::html`) and `$js` (`HtmlEscaper::js`) alongside `$data` keys.
     *
     * @param array<string, mixed> $data
     */
    public function renderPhp(string $template, array $data = []): string
    {
        $merged = array_merge($this->shared, $data);
        $file = $this->resolveTemplatePath($template);
        return $this->renderPhpFile($file, $merged);
    }

    /**
     * Resolve a template name to an absolute path strictly within `$viewsPath`.
     */
    public function resolveTemplatePath(string $template): string
    {
        if ($this->viewsPath === '') {
            throw new TemplateException('Views path is not configured on TemplateEngine.');
        }

        if ($template === '' || str_contains($template, "\0")) {
            throw new TemplateException('Invalid template name.');
        }

        $normalized = str_replace('\\', '/', trim($template));
        if (str_starts_with($normalized, '/') || preg_match('#(?:^|/)\.\.(?:/|$)#', $normalized) === 1) {
            throw new TemplateException("Path traversal detected in template name: {$template}");
        }

        $realBase = realpath($this->viewsPath);
        if ($realBase === false || !is_dir($realBase)) {
            throw new TemplateException("Views directory does not exist: {$this->viewsPath}");
        }

        $candidates = $this->buildCandidates($normalized);
        foreach ($candidates as $relative) {
            $fullPath = $realBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $realFile = realpath($fullPath);
            if ($realFile !== false && is_file($realFile)) {
                if (!str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)) {
                    throw new TemplateException("Template resolves outside views directory: {$template}");
                }
                return $realFile;
            }
        }

        throw new TemplateException("Template not found: {$template}");
    }

    /**
     * @return list<string>
     */
    private function buildCandidates(string $normalized): array
    {
        $knownExtensions = ['.html.php', '.html', '.php', '.tpl'];
        foreach ($knownExtensions as $ext) {
            if (str_ends_with($normalized, $ext)) {
                return [$normalized];
            }
        }

        $pathBase = str_replace('.', '/', $normalized);
        return [
            $pathBase . '.html',
            $pathBase . '.html.php',
            $pathBase . '.php',
            $pathBase . '.tpl',
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderPhpFile(string $file, array $data): string
    {
        $renderer = static function (string $__gemvcTemplateFile, array $__gemvcTemplateData): string {
            $e = static fn (mixed $value): string => HtmlEscaper::html($value);
            $js = static fn (mixed $value): string => HtmlEscaper::js($value);
            $url = static fn (string $value): string => HtmlEscaper::url($value);

            extract($__gemvcTemplateData, EXTR_SKIP);

            ob_start();
            try {
                include $__gemvcTemplateFile;
                $output = ob_get_contents();
                return is_string($output) ? $output : '';
            } finally {
                ob_end_clean();
            }
        };

        return $renderer($file, $data);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $childSections
     */
    private function renderLayout(string $layout, array $data, array $childSections, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            throw new TemplateException('Maximum template nesting depth exceeded.');
        }

        $file = $this->resolveTemplatePath($layout);
        if (str_ends_with($file, '.php') && !str_ends_with($file, '.html.php')) {
            $layoutData = array_merge($data, ['sections' => $childSections]);
            foreach ($childSections as $secName => $secHtml) {
                $layoutData[$secName] = $secHtml;
            }
            return $this->renderPhpFile($file, $layoutData);
        }

        $source = file_get_contents($file);
        if ($source === false) {
            throw new TemplateException("Failed to read layout file: {$layout}");
        }

        return $this->renderSource($source, $data, null, 'content', $childSections, $depth);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $incomingSections
     */
    private function renderSource(
        string $source,
        array $data,
        ?string $explicitLayout,
        string $layoutSection,
        array $incomingSections,
        int $depth,
    ): string {
        if ($depth > self::MAX_DEPTH) {
            throw new TemplateException('Maximum template nesting depth exceeded.');
        }

        // Strip template comments {# ... #}
        $clean = preg_replace('/\{#.*?#\}/s', '', $source);
        $clean = is_string($clean) ? $clean : $source;

        // Detect @extends('layout')
        $extendsLayout = null;
        if (preg_match('/@extends\(\s*[\'"]([^\'"]+)[\'"]\s*\)/', $clean, $extMatch) === 1) {
            $extendsLayout = $extMatch[1];
            $stripped = preg_replace('/@extends\(\s*[\'"][^\'"]+[\'"]\s*\)\s*/', '', $clean, 1);
            $clean = is_string($stripped) ? $stripped : $clean;
        }

        $targetLayout = $explicitLayout ?? $extendsLayout;

        if ($targetLayout !== null) {
            $sections = $incomingSections;

            // Extract block sections: @section('name') ... @endsection
            $clean = (string) preg_replace_callback(
                '/@section\(\s*[\'"]([^\'"]+)[\'"]\s*\)(.*?)@endsection/s',
                function (array $matches) use ($data, &$sections, $depth): string {
                    $name = $matches[1];
                    $body = $matches[2];
                    if (!array_key_exists($name, $sections)) {
                        $sections[$name] = $this->evaluateBlock($body, $data, $sections, $depth);
                    }
                    return '';
                },
                $clean
            );

            // Extract inline sections: @section('name', 'value' | expression)
            $clean = (string) preg_replace_callback(
                '/@section\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*(.+?)\s*\)/',
                function (array $matches) use ($data, &$sections): string {
                    $name = $matches[1];
                    $expr = $matches[2];
                    if (!array_key_exists($name, $sections)) {
                        $sections[$name] = HtmlEscaper::html($this->evaluateExpression($expr, $data));
                    }
                    return '';
                },
                $clean
            );

            // If no explicit section was defined for $layoutSection, render remaining body into it
            if (!array_key_exists($layoutSection, $sections)) {
                $remaining = trim($clean);
                if ($remaining !== '') {
                    $sections[$layoutSection] = $this->evaluateBlock($clean, $data, $sections, $depth);
                }
            }

            return $this->renderLayout($targetLayout, $data, $sections, $depth + 1);
        }

        return $this->evaluateBlock($clean, $data, $incomingSections, $depth);
    }

    /**
     * Tokenize, parse, and evaluate a template block.
     *
     * @param array<string, mixed> $data
     * @param array<string, string> $sections
     */
    private function evaluateBlock(string $source, array $data, array $sections, int $depth): string
    {
        $tokens = $this->tokenize($source);
        $index = 0;
        $nodes = $this->parseNodes($tokens, $index, []);
        return $this->renderNodes($nodes, $data, $sections, $depth);
    }

    /**
     * @return list<array{type: string, value: string}>
     */
    private function tokenize(string $source): array
    {
        $pattern = '/(\{\{\s*.*?\s*\}\}|\{!!\s*.*?\s*!!\}|@if\s*\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)|@elseif\s*\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)|@else\b|@endif\b|@foreach\s*\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)|@endforeach\b|@include\s*\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)|@yield\s*\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\))/s';

        $parts = preg_split($pattern, $source, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            return [['type' => 'text', 'value' => $source]];
        }

        $tokens = [];
        foreach ($parts as $part) {
            if (str_starts_with($part, '{{') && str_ends_with($part, '}}')) {
                $tokens[] = ['type' => 'echo', 'value' => trim(substr($part, 2, -2))];
            } elseif (str_starts_with($part, '{!!') && str_ends_with($part, '!!}')) {
                $tokens[] = ['type' => 'raw', 'value' => trim(substr($part, 3, -3))];
            } elseif (preg_match('/^@if\s*\((.*)\)$/s', $part, $m) === 1) {
                $tokens[] = ['type' => 'if', 'value' => trim($m[1])];
            } elseif (preg_match('/^@elseif\s*\((.*)\)$/s', $part, $m) === 1) {
                $tokens[] = ['type' => 'elseif', 'value' => trim($m[1])];
            } elseif ($part === '@else') {
                $tokens[] = ['type' => 'else', 'value' => ''];
            } elseif ($part === '@endif') {
                $tokens[] = ['type' => 'endif', 'value' => ''];
            } elseif (preg_match('/^@foreach\s*\((.*)\)$/s', $part, $m) === 1) {
                $tokens[] = ['type' => 'foreach', 'value' => trim($m[1])];
            } elseif ($part === '@endforeach') {
                $tokens[] = ['type' => 'endforeach', 'value' => ''];
            } elseif (preg_match('/^@include\s*\((.*)\)$/s', $part, $m) === 1) {
                $tokens[] = ['type' => 'include', 'value' => trim($m[1])];
            } elseif (preg_match('/^@yield\s*\((.*)\)$/s', $part, $m) === 1) {
                $tokens[] = ['type' => 'yield', 'value' => trim($m[1])];
            } else {
                $tokens[] = ['type' => 'text', 'value' => $part];
            }
        }

        return $tokens;
    }

    /**
     * @param list<array{type: string, value: string}> $tokens
     * @param list<string> $stopTypes
     * @return list<array<string, mixed>>
     */
    private function parseNodes(array $tokens, int &$index, array $stopTypes): array
    {
        $nodes = [];
        $count = count($tokens);

        while ($index < $count) {
            $token = $tokens[$index];
            $type = $token['type'];

            if (in_array($type, $stopTypes, true)) {
                return $nodes;
            }

            if (in_array($type, ['elseif', 'else', 'endif', 'endforeach'], true)) {
                throw new TemplateException("Unexpected directive @{$type} without matching opening block.");
            }

            if ($type === 'if') {
                $nodes[] = $this->parseIf($tokens, $index);
                continue;
            }

            if ($type === 'foreach') {
                $nodes[] = $this->parseForeach($tokens, $index);
                continue;
            }

            $nodes[] = $token;
            $index++;
        }

        if ($stopTypes !== []) {
            $expected = implode(' or ', array_map(static fn (string $t): string => "@{$t}", $stopTypes));
            throw new TemplateException("Unclosed template block; expected {$expected}.");
        }

        return $nodes;
    }

    /**
     * @param list<array{type: string, value: string}> $tokens
     * @return array<string, mixed>
     */
    private function parseIf(array $tokens, int &$index): array
    {
        $branches = [];
        $condition = $tokens[$index]['value'];
        $index++;

        $body = $this->parseNodes($tokens, $index, ['elseif', 'else', 'endif']);
        $branches[] = ['condition' => $condition, 'body' => $body];

        while ($index < count($tokens) && $tokens[$index]['type'] === 'elseif') {
            $elseifCond = $tokens[$index]['value'];
            $index++;
            $elseifBody = $this->parseNodes($tokens, $index, ['elseif', 'else', 'endif']);
            $branches[] = ['condition' => $elseifCond, 'body' => $elseifBody];
        }

        $elseBody = [];
        if ($index < count($tokens) && $tokens[$index]['type'] === 'else') {
            $index++;
            $elseBody = $this->parseNodes($tokens, $index, ['endif']);
        }

        if ($index >= count($tokens) || $tokens[$index]['type'] !== 'endif') {
            throw new TemplateException('Unclosed @if block; expected @endif.');
        }
        $index++;

        return [
            'type' => 'if_node',
            'branches' => $branches,
            'else' => $elseBody,
        ];
    }

    /**
     * @param list<array{type: string, value: string}> $tokens
     * @return array<string, mixed>
     */
    private function parseForeach(array $tokens, int &$index): array
    {
        $header = $tokens[$index]['value'];
        $index++;

        if (preg_match('/^(.+?)\s+as\s+\$?([A-Za-z_][A-Za-z0-9_]*)(?:\s*=>\s*\$?([A-Za-z_][A-Za-z0-9_]*))?$/s', $header, $m) !== 1) {
            throw new TemplateException("Invalid @foreach syntax: @foreach({$header})");
        }

        $iterableExpr = trim($m[1]);
        $keyVar = isset($m[3]) ? $m[2] : null;
        $valueVar = isset($m[3]) ? $m[3] : $m[2];

        $body = $this->parseNodes($tokens, $index, ['endforeach']);
        if ($index >= count($tokens) || $tokens[$index]['type'] !== 'endforeach') {
            throw new TemplateException('Unclosed @foreach block; expected @endforeach.');
        }
        $index++;

        return [
            'type' => 'foreach_node',
            'iterable' => $iterableExpr,
            'keyVar' => $keyVar,
            'valueVar' => $valueVar,
            'body' => $body,
        ];
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @param array<string, mixed> $data
     * @param array<string, string> $sections
     */
    private function renderNodes(array $nodes, array $data, array $sections, int $depth): string
    {
        $output = '';

        foreach ($nodes as $node) {
            $type = is_string($node['type'] ?? null) ? $node['type'] : '';

            if ($type === 'text') {
                $val = $node['value'] ?? '';
                $output .= is_string($val) ? $val : '';
            } elseif ($type === 'echo') {
                $expr = is_string($node['value'] ?? null) ? $node['value'] : '';
                $output .= HtmlEscaper::html($this->evaluateExpression($expr, $data));
            } elseif ($type === 'raw') {
                $expr = is_string($node['value'] ?? null) ? $node['value'] : '';
                $output .= HtmlEscaper::stringify($this->evaluateExpression($expr, $data));
            } elseif ($type === 'yield') {
                $args = is_string($node['value'] ?? null) ? $node['value'] : '';
                $output .= $this->evaluateYield($args, $data, $sections);
            } elseif ($type === 'include') {
                $args = is_string($node['value'] ?? null) ? $node['value'] : '';
                $output .= $this->evaluateInclude($args, $data, $sections, $depth);
            } elseif ($type === 'if_node') {
                $branches = is_array($node['branches'] ?? null) ? $node['branches'] : [];
                $matched = false;
                foreach ($branches as $branch) {
                    if (!is_array($branch)) {
                        continue;
                    }
                    $cond = is_string($branch['condition'] ?? null) ? $branch['condition'] : '';
                    if ($this->isTruthy($this->evaluateExpression($cond, $data))) {
                        /** @var list<array<string, mixed>> $branchBody */
                        $branchBody = is_array($branch['body'] ?? null) ? $branch['body'] : [];
                        $output .= $this->renderNodes($branchBody, $data, $sections, $depth);
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    /** @var list<array<string, mixed>> $elseBody */
                    $elseBody = is_array($node['else'] ?? null) ? $node['else'] : [];
                    $output .= $this->renderNodes($elseBody, $data, $sections, $depth);
                }
            } elseif ($type === 'foreach_node') {
                $iterableExpr = is_string($node['iterable'] ?? null) ? $node['iterable'] : '';
                $keyVar = is_string($node['keyVar'] ?? null) ? $node['keyVar'] : null;
                $valueVar = is_string($node['valueVar'] ?? null) ? $node['valueVar'] : 'item';
                /** @var list<array<string, mixed>> $loopBody */
                $loopBody = is_array($node['body'] ?? null) ? $node['body'] : [];

                $iterable = $this->evaluateExpression($iterableExpr, $data);
                if (is_iterable($iterable)) {
                    foreach ($iterable as $k => $v) {
                        $loopData = $data;
                        if ($keyVar !== null) {
                            $loopData[$keyVar] = $k;
                        }
                        $loopData[$valueVar] = $v;
                        $output .= $this->renderNodes($loopBody, $loopData, $sections, $depth);
                    }
                }
            }
        }

        return $output;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $sections
     */
    private function evaluateYield(string $args, array $data, array $sections): string
    {
        $parts = $this->splitTopLevel($args, ',');
        $name = HtmlEscaper::stringify($this->evaluateExpression($parts[0] ?? '', $data));

        if (array_key_exists($name, $sections)) {
            return $sections[$name];
        }

        if (isset($parts[1])) {
            return HtmlEscaper::html($this->evaluateExpression($parts[1], $data));
        }

        return '';
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $sections
     */
    private function evaluateInclude(string $args, array $data, array $sections, int $depth): string
    {
        if ($depth + 1 > self::MAX_DEPTH) {
            throw new TemplateException('Maximum @include nesting depth exceeded.');
        }

        $parts = $this->splitTopLevel($args, ',');
        $partialName = HtmlEscaper::stringify($this->evaluateExpression($parts[0] ?? '', $data));

        $partialData = $data;
        if (isset($parts[1])) {
            $extra = $this->evaluateArrayLiteral(trim($parts[1]), $data);
            $partialData = array_merge($partialData, $extra);
        }

        $file = $this->resolveTemplatePath($partialName);
        if (str_ends_with($file, '.php') && !str_ends_with($file, '.html.php')) {
            return $this->renderPhpFile($file, $partialData);
        }

        $source = file_get_contents($file);
        if ($source === false) {
            throw new TemplateException("Failed to read partial template: {$partialName}");
        }

        return $this->renderSource($source, $partialData, null, 'content', $sections, $depth + 1);
    }

    /**
     * Parse a simple associative array literal `['key' => expr, ...]` for `@include`.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function evaluateArrayLiteral(string $expr, array $data): array
    {
        if (!str_starts_with($expr, '[') || !str_ends_with($expr, ']')) {
            $resolved = $this->evaluateExpression($expr, $data);
            if (is_array($resolved)) {
                /** @var array<string, mixed> $out */
                $out = [];
                foreach ($resolved as $k => $v) {
                    $out[(string) $k] = $v;
                }
                return $out;
            }
            return [];
        }

        $inner = trim(substr($expr, 1, -1));
        if ($inner === '') {
            return [];
        }

        $entries = $this->splitTopLevel($inner, ',');
        $result = [];
        foreach ($entries as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $pair = $this->splitTopLevel($entry, '=>');
            if (count($pair) === 2) {
                $key = HtmlEscaper::stringify($this->evaluateExpression($pair[0], $data));
                $result[$key] = $this->evaluateExpression($pair[1], $data);
            }
        }

        return $result;
    }

    /**
     * Evaluate a template expression (dot-notation variables, literals, comparisons, `??`, `&&`, `||`, `!`).
     *
     * @param array<string, mixed> $data
     */
    private function evaluateExpression(string $expr, array $data): mixed
    {
        $expr = trim($expr);
        if ($expr === '') {
            return null;
        }

        // Strip matching outer parentheses
        while (str_starts_with($expr, '(') && str_ends_with($expr, ')') && $this->hasMatchingOuterParens($expr)) {
            $expr = trim(substr($expr, 1, -1));
        }

        // Null coalescing (lowest precedence)
        $coalesceParts = $this->splitTopLevel($expr, '??');
        if (count($coalesceParts) > 1) {
            foreach ($coalesceParts as $part) {
                $val = $this->evaluateExpression($part, $data);
                if ($val !== null) {
                    return $val;
                }
            }
            return null;
        }

        // Logical OR
        $orParts = $this->splitTopLevel($expr, '||');
        if (count($orParts) > 1) {
            foreach ($orParts as $part) {
                if ($this->isTruthy($this->evaluateExpression($part, $data))) {
                    return true;
                }
            }
            return false;
        }

        // Logical AND
        $andParts = $this->splitTopLevel($expr, '&&');
        if (count($andParts) > 1) {
            foreach ($andParts as $part) {
                if (!$this->isTruthy($this->evaluateExpression($part, $data))) {
                    return false;
                }
            }
            return true;
        }

        // Comparison operators
        foreach (['===', '!==', '==', '!=', '>=', '<=', '>', '<'] as $op) {
            $cmpParts = $this->splitTopLevel($expr, $op);
            if (count($cmpParts) === 2) {
                $left = $this->evaluateExpression($cmpParts[0], $data);
                $right = $this->evaluateExpression($cmpParts[1], $data);
                return $this->compare($left, $right, $op);
            }
        }

        // Logical NOT
        if (str_starts_with($expr, '!')) {
            return !$this->isTruthy($this->evaluateExpression(substr($expr, 1), $data));
        }

        // Quoted string literal
        if (
            (str_starts_with($expr, "'") && str_ends_with($expr, "'") && strlen($expr) >= 2)
            || (str_starts_with($expr, '"') && str_ends_with($expr, '"') && strlen($expr) >= 2)
        ) {
            $quote = $expr[0];
            $inner = substr($expr, 1, -1);
            return str_replace(['\\' . $quote, '\\\\'], [$quote, '\\'], $inner);
        }

        // Boolean / null literals
        $lower = strtolower($expr);
        if ($lower === 'true') {
            return true;
        }
        if ($lower === 'false') {
            return false;
        }
        if ($lower === 'null') {
            return null;
        }

        // Numeric literals
        if (preg_match('/^-?\d+$/', $expr) === 1) {
            return (int) $expr;
        }
        if (preg_match('/^-?\d+\.\d+$/', $expr) === 1) {
            return (float) $expr;
        }

        // Variable / dot-notation path lookup (optional leading `$`)
        $path = ltrim($expr, '$');
        return $this->resolvePath($path, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function resolvePath(string $path, array $data): mixed
    {
        if (array_key_exists($path, $data)) {
            return $data[$path];
        }

        $segments = explode('.', $path);
        $current = $data;

        foreach ($segments as $segment) {
            if ($segment === '') {
                return null;
            }

            if (is_array($current)) {
                if (array_key_exists($segment, $current)) {
                    $current = $current[$segment];
                    continue;
                }
                if (ctype_digit($segment) && array_key_exists((int) $segment, $current)) {
                    $current = $current[(int) $segment];
                    continue;
                }
                return null;
            }

            if (is_object($current)) {
                if ($current instanceof \ArrayAccess && $current->offsetExists($segment)) {
                    $current = $current->offsetGet($segment);
                    continue;
                }
                if (property_exists($current, $segment)) {
                    $ref = new \ReflectionProperty($current, $segment);
                    if ($ref->isPublic()) {
                        $current = $ref->getValue($current);
                        continue;
                    }
                }
                $getter = 'get' . ucfirst($segment);
                if (method_exists($current, $getter)) {
                    $refMethod = new \ReflectionMethod($current, $getter);
                    if ($refMethod->isPublic() && $refMethod->getNumberOfRequiredParameters() === 0) {
                        $current = $refMethod->invoke($current);
                        continue;
                    }
                }
                return null;
            }

            return null;
        }

        return $current;
    }

    private function compare(mixed $left, mixed $right, string $op): bool
    {
        return match ($op) {
            '===' => $left === $right,
            '!==' => $left !== $right,
            '==' => $left == $right,
            '!=' => $left != $right,
            '>' => $left > $right,
            '<' => $left < $right,
            '>=' => $left >= $right,
            '<=' => $left <= $right,
            default => false,
        };
    }

    private function isTruthy(mixed $value): bool
    {
        if ($value === null || $value === false || $value === '' || $value === 0 || $value === 0.0 || $value === []) {
            return false;
        }
        return true;
    }

    /**
     * Split a string on a delimiter only at nesting depth 0 and outside single/double quotes.
     *
     * @return list<string>
     */
    private function splitTopLevel(string $input, string $delimiter): array
    {
        $parts = [];
        $len = strlen($input);
        $delimLen = strlen($delimiter);
        $depth = 0;
        $inQuote = null;
        $buffer = '';

        for ($i = 0; $i < $len; $i++) {
            $ch = $input[$i];

            if ($inQuote !== null) {
                $buffer .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $buffer .= $input[++$i];
                } elseif ($ch === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }

            if ($ch === "'" || $ch === '"') {
                $inQuote = $ch;
                $buffer .= $ch;
                continue;
            }

            if ($ch === '(' || $ch === '[') {
                $depth++;
                $buffer .= $ch;
                continue;
            }

            if ($ch === ')' || $ch === ']') {
                $depth = max(0, $depth - 1);
                $buffer .= $ch;
                continue;
            }

            if ($depth === 0 && substr($input, $i, $delimLen) === $delimiter) {
                // Avoid matching '=' inside '==' or '===' or '!=' or '>=' or '<=' or '=>'
                if ($delimiter === '>' || $delimiter === '<') {
                    $prev = $i > 0 ? $input[$i - 1] : '';
                    $next = $i + 1 < $len ? $input[$i + 1] : '';
                    if ($next === '=' || $prev === '=') {
                        $buffer .= $ch;
                        continue;
                    }
                }
                if ($delimiter === '==' || $delimiter === '!=') {
                    $next = $i + 2 < $len ? $input[$i + 2] : '';
                    if ($next === '=') {
                        $buffer .= $ch;
                        continue;
                    }
                }

                $parts[] = trim($buffer);
                $buffer = '';
                $i += $delimLen - 1;
                continue;
            }

            $buffer .= $ch;
        }

        $parts[] = trim($buffer);
        return $parts;
    }

    private function hasMatchingOuterParens(string $expr): bool
    {
        $len = strlen($expr);
        $depth = 0;
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $expr[$i];
            if ($inQuote !== null) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $inQuote = $ch;
                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0 && $i < $len - 1) {
                    return false;
                }
            }
        }

        return $depth === 0;
    }
}