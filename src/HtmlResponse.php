<?php

declare(strict_types=1);

namespace Gemvc\Response\Html;

use Gemvc\Response\Contracts\DocumentableResponseInterface;
use Gemvc\Response\Contracts\ResponseDocSpec;
use Gemvc\Response\Contracts\ResponseInterface;

/**
 * Opt-in HTML web page HTTP response for GEMVC (Apache, Nginx PHP-FPM, FrankenPHP, OpenSwoole).
 *
 * Supports raw HTML strings, XSS-safe file templates, inline template strings, layouts,
 * partials, isolated `.php` views, and fluent data injection (`with()`, `withData()`, `withLayout()`).
 */
class HtmlResponse implements ResponseInterface, DocumentableResponseInterface
{
    private static ?TemplateEngine $defaultEngine = null;

    private string $rawContent = '';
    private ?string $viewTemplate = null;
    private ?string $inlineTemplate = null;
    private ?string $layout = null;
    private string $layoutSection = 'content';
    private ?TemplateEngine $engine = null;
    private ?string $renderedCache = null;

    /** @var array<string, mixed> */
    private array $data = [];

    private int $statusCode;

    /** @var array<string, string|list<string>> */
    private array $headers;

    /**
     * @param string $content Raw HTML content
     * @param int $statusCode HTTP status code
     * @param array<string, string|list<string>> $headers Additional HTTP headers
     */
    public function __construct(string $content = '', int $statusCode = 200, array $headers = [])
    {
        $this->rawContent = $content;
        $this->statusCode = $statusCode;
        $this->headers = array_merge(['Content-Type' => self::mediaType()], $headers);
    }

    /**
     * Configure a default views directory for `HtmlResponse::view()` calls.
     */
    public static function configureViewsPath(string $viewsPath): TemplateEngine
    {
        self::$defaultEngine = new TemplateEngine($viewsPath);
        return self::$defaultEngine;
    }

    /**
     * Set or reset the shared default {@see TemplateEngine}.
     */
    public static function setDefaultEngine(?TemplateEngine $engine): void
    {
        self::$defaultEngine = $engine;
    }

    /**
     * Return the configured default {@see TemplateEngine} (or an empty instance for inline templates).
     */
    public static function getDefaultEngine(): TemplateEngine
    {
        return self::$defaultEngine ??= new TemplateEngine();
    }

    /**
     * Drop-in factory method for raw HTML content.
     *
     * @param array<string, string|list<string>> $headers
     */
    public static function create(string $content = '', int $statusCode = 200, array $headers = []): self
    {
        return new self($content, $statusCode, $headers);
    }

    /**
     * Create a 200 OK HTML response from raw HTML.
     *
     * @param array<string, string|list<string>> $headers
     */
    public static function ok(string $content, array $headers = []): self
    {
        return new self($content, 200, $headers);
    }

    /**
     * Create a 404 Not Found HTML response.
     *
     * @param array<string, string|list<string>> $headers
     */
    public static function notFound(string $content = '<h1>404 Not Found</h1>', array $headers = []): self
    {
        return new self($content, 404, $headers);
    }

    /**
     * Create an error HTML response (default 500).
     *
     * @param array<string, string|list<string>> $headers
     */
    public static function error(
        string $content = '<h1>500 Internal Server Error</h1>',
        int $statusCode = 500,
        array $headers = [],
    ): self {
        return new self($content, $statusCode, $headers);
    }

    /**
     * Create an HTTP redirect response with header-injection protection.
     *
     * @param array<string, string|list<string>> $headers
     */
    public static function redirect(string $location, int $statusCode = 302, array $headers = []): self
    {
        $safeLocation = str_replace(["\r", "\n", "\0"], '', $location);
        $mergedHeaders = array_merge($headers, ['Location' => $safeLocation]);
        $escapedUrl = HtmlEscaper::url($safeLocation);
        $body = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Redirecting</title></head>'
            . '<body><p>Redirecting to <a href="' . $escapedUrl . '">' . HtmlEscaper::html($safeLocation) . '</a>.</p></body></html>';

        return new self($body, $statusCode, $mergedHeaders);
    }

    /**
     * Create an HTML response rendered from a template/view file via {@see TemplateEngine}.
     *
     * @param array<string, mixed> $data
     * @param array<string, string|list<string>> $headers
     */
    public static function view(
        string $template,
        array $data = [],
        int $statusCode = 200,
        array $headers = [],
        ?TemplateEngine $engine = null,
    ): self {
        $response = new self('', $statusCode, $headers);
        $response->viewTemplate = $template;
        $response->data = $data;
        $response->engine = $engine;
        return $response;
    }

    /**
     * Create an HTML response rendered from an inline template string.
     *
     * @param array<string, mixed> $data
     * @param array<string, string|list<string>> $headers
     */
    public static function template(
        string $templateString,
        array $data = [],
        int $statusCode = 200,
        array $headers = [],
        ?TemplateEngine $engine = null,
    ): self {
        $response = new self('', $statusCode, $headers);
        $response->inlineTemplate = $templateString;
        $response->data = $data;
        $response->engine = $engine;
        return $response;
    }

    /**
     * Inject a single variable into the template context.
     */
    public function with(string $key, mixed $value): self
    {
        $this->data[$key] = $value;
        $this->renderedCache = null;
        return $this;
    }

    /**
     * Merge multiple variables into the template context.
     *
     * @param array<string, mixed> $data
     */
    public function withData(array $data): self
    {
        foreach ($data as $key => $value) {
            $this->data[$key] = $value;
        }
        $this->renderedCache = null;
        return $this;
    }

    /**
     * Wrap this view or raw HTML content inside a layout template.
     */
    public function withLayout(string $layout, string $section = 'content'): self
    {
        $this->layout = $layout;
        $this->layoutSection = $section;
        $this->renderedCache = null;
        return $this;
    }

    /**
     * Attach a specific {@see TemplateEngine} instance to this response.
     */
    public function withEngine(TemplateEngine $engine): self
    {
        $this->engine = $engine;
        $this->renderedCache = null;
        return $this;
    }

    /**
     * Set the HTTP status code.
     */
    public function withStatus(int $statusCode): self
    {
        $this->statusCode = $statusCode;
        return $this;
    }

    /**
     * Set a single response header (or list of header values such as multiple `Set-Cookie` headers).
     *
     * @param string|list<string> $value
     */
    public function withHeader(string $name, string|array $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /**
     * Merge multiple response headers.
     *
     * @param array<string, string|list<string>> $headers
     */
    public function withHeaders(array $headers): self
    {
        foreach ($headers as $name => $value) {
            $this->headers[$name] = $value;
        }
        return $this;
    }

    /**
     * Attach standard HTML web security headers (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, optional CSP).
     */
    public function withSecurityHeaders(bool $includeCsp = false): self
    {
        $this->headers['X-Content-Type-Options'] = 'nosniff';
        $this->headers['X-Frame-Options'] = 'SAMEORIGIN';
        $this->headers['Referrer-Policy'] = 'strict-origin-when-cross-origin';
        if ($includeCsp) {
            $this->headers['Content-Security-Policy'] = "default-src 'self'";
        }
        return $this;
    }

    /**
     * Return all data currently injected into this response.
     *
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * Render (if needed) and return the final HTML response body.
     */
    public function getBody(): string
    {
        if ($this->renderedCache !== null) {
            return $this->renderedCache;
        }

        if ($this->viewTemplate !== null) {
            $engine = $this->engine ?? self::getDefaultEngine();
            $this->renderedCache = $engine->render(
                $this->viewTemplate,
                $this->data,
                $this->layout,
                $this->layoutSection
            );
            return $this->renderedCache;
        }

        if ($this->inlineTemplate !== null) {
            $engine = $this->engine ?? self::getDefaultEngine();
            $this->renderedCache = $engine->renderString(
                $this->inlineTemplate,
                $this->data,
                $this->layout,
                $this->layoutSection
            );
            return $this->renderedCache;
        }

        if ($this->layout !== null) {
            $engine = $this->engine ?? self::getDefaultEngine();
            $layoutSource = "@extends('{$this->layout}')\n@section('{$this->layoutSection}'){!! __gemvc_raw_content !!}@endsection";
            $this->renderedCache = $engine->renderString(
                $layoutSource,
                array_merge($this->data, ['__gemvc_raw_content' => $this->rawContent])
            );
            return $this->renderedCache;
        }

        $this->renderedCache = $this->rawContent;
        return $this->renderedCache;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getContentType(): string
    {
        $ct = $this->headers['Content-Type'] ?? self::mediaType();
        return is_string($ct) ? $ct : self::mediaType();
    }

    /**
     * @return array<string, string|list<string>>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function show(): void
    {
        $body = $this->getBody();

        http_response_code($this->statusCode);
        foreach ($this->headers as $name => $value) {
            if (is_array($value)) {
                foreach ($value as $single) {
                    header("{$name}: {$single}", false);
                }
            } else {
                header("{$name}: {$value}", true);
            }
        }

        echo $body;
    }

    public function showSwoole(object $response): void
    {
        $body = $this->getBody();

        foreach ($this->headers as $name => $value) {
            if (is_array($value)) {
                foreach ($value as $single) {
                    // @phpstan-ignore-next-line
                    $response->header($name, $single);
                }
            } else {
                // @phpstan-ignore-next-line
                $response->header($name, $value);
            }
        }

        // @phpstan-ignore-next-line
        $response->status($this->statusCode);
        // @phpstan-ignore-next-line
        $response->end($body);
    }

    public static function mediaType(): string
    {
        return 'text/html; charset=utf-8';
    }

    public static function documentExample(mixed $example, int $statusCode = 200): ResponseDocSpec
    {
        if (is_string($example) && $example !== '') {
            $body = $example;
        } elseif (is_array($example) && $example !== []) {
            $items = '';
            foreach ($example as $key => $value) {
                $items .= '<li><strong>' . HtmlEscaper::html((string) $key) . ':</strong> '
                    . HtmlEscaper::html($value) . '</li>';
            }
            $body = "<!DOCTYPE html>\n<html>\n<body>\n<ul>{$items}</ul>\n</body>\n</html>";
        } else {
            $body = "<!DOCTYPE html>\n<html>\n<body>\n<h1>HTML Page</h1>\n</body>\n</html>";
        }

        return new ResponseDocSpec(
            mediaType: self::mediaType(),
            syntaxHint: ResponseDocSpec::SYNTAX_HTML,
            exampleBody: $body,
            statusCode: $statusCode,
        );
    }
}