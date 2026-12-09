<?php

declare(strict_types=1);

namespace Gemvc\Response\Html;

/**
 * XSS-safe escaping helpers for HTML text, attributes, inline JavaScript/JSON, and URLs.
 */
final class HtmlEscaper
{
    /**
     * Escape a value for safe output in HTML text or attribute context.
     */
    public static function html(mixed $value): string
    {
        return htmlspecialchars(
            self::stringify($value),
            ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
            'UTF-8',
            true
        );
    }

    /**
     * Alias of {@see self::html()} for HTML attribute values.
     */
    public static function attr(mixed $value): string
    {
        return self::html($value);
    }

    /**
     * Encode a value as XSS-safe JSON for embedding inside `<script>` tags or `data-*` attributes.
     *
     * Escapes `<`, `>`, `&`, `'`, and `"` to prevent `</script>` breakouts.
     */
    public static function js(mixed $value): string
    {
        $encoded = json_encode(
            $value,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
        );

        return is_string($encoded) ? $encoded : 'null';
    }

    /**
     * Sanitize and escape a URL for `href`/`src` attributes.
     *
     * Allows relative URLs and `http:`, `https:`, `mailto:`, `tel:` schemes.
     * Rejects dangerous schemes (`javascript:`, `vbscript:`, `data:`, etc.) by returning `#`.
     */
    public static function url(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return '';
        }

        // Strip ASCII control characters that browsers ignore when sniffing schemes
        $normalized = preg_replace('/[\x00-\x20]+/', '', $trimmed);
        if (!is_string($normalized) || $normalized === '') {
            return '';
        }

        // Relative URLs (starting with /, #, ?, ./, ../) are safe as long as they are not protocol-relative (//)
        if (
            str_starts_with($normalized, '#')
            || str_starts_with($normalized, '?')
            || str_starts_with($normalized, './')
            || str_starts_with($normalized, '../')
            || (str_starts_with($normalized, '/') && !str_starts_with($normalized, '//'))
        ) {
            return self::html($trimmed);
        }

        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.-]*):/', $normalized, $matches) === 1) {
            $scheme = strtolower($matches[1]);
            if (!in_array($scheme, ['http', 'https', 'mailto', 'tel'], true)) {
                return '#';
            }
            return self::html($trimmed);
        }

        // Plain relative path without scheme (e.g. "images/logo.png")
        if (!str_starts_with($normalized, '//')) {
            return self::html($trimmed);
        }

        return '#';
    }

    /**
     * Convert an arbitrary PHP value into a string representation.
     */
    public static function stringify(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE);
        return is_string($encoded) ? $encoded : '';
    }
}