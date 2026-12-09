# gemvc/response-html

Opt-in HTML web page response, XSS-safe template engine, layouts, and data injection for the [GEMVC](https://gemvc.de) framework ecosystem, implementing [`gemvc/response-contracts`](https://github.com/gemvc/response-contracts).

## Features

- Implements `ResponseInterface` across Apache, Nginx PHP-FPM, FrankenPHP, and OpenSwoole (never calls `die()`/`exit()`).
- Implements `DocumentableResponseInterface` for automatic HTML API documentation (`ResponseDocSpec::SYNTAX_HTML`).
- Zero-dependency, XSS-safe `TemplateEngine` (pure PHP parser/evaluator — no `eval()`, no temporary compiled files):
  - Auto-escaped output: `{{ user.name }}`, `{{ title ?? 'Untitled' }}`
  - Raw trusted HTML output: `{!! html !!}`
  - Template comments: `{# ignored #}`
  - Layout inheritance: `@extends('layouts/app')`, `@section('content') ... @endsection`, `@section('title', 'Home')`, `@yield('content', 'Default')`
  - Partials: `@include('partials/header')`, `@include('partials/card', ['title' => item.name])`
  - Control flow: `@if` / `@elseif` / `@else` / `@endif`, `@foreach(items as item)` / `@foreach(items as key => item)` / `@endforeach`
  - Isolated plain `.php` views (static closure scope with `$e`, `$js`, and `$url` escapers)
  - Strict path-traversal protection for template resolution
- Fluent data injection & response builders: `with()`, `withData()`, `withLayout()`, `withStatus()`, `withHeader()`, `withHeaders()`, `withSecurityHeaders()`.
- Dedicated `HtmlEscaper` helpers (`html()`, `attr()`, `js()`, `url()`).

## Installation

```bash
composer require gemvc/response-html
```

## Usage

### Raw HTML Response

```php
use Gemvc\Response\Html\HtmlResponse;

public function landing(): HtmlResponse
{
    return HtmlResponse::ok('<h1>Welcome to GEMVC</h1>')
        ->withSecurityHeaders();
}
```

### Views, Layouts & Fluent Data Injection

Configure your views directory once (e.g. in bootstrap):

```php
use Gemvc\Response\Html\HtmlResponse;

HtmlResponse::configureViewsPath(__DIR__ . '/views');
```

Return a rendered view from a Service/Controller:

```php
use Gemvc\Response\Html\HtmlResponse;

public function dashboard(): HtmlResponse
{
    return HtmlResponse::view('pages/dashboard')
        ->with('title', 'Dashboard')
        ->withData([
            'user' => ['name' => 'Ali', 'isAdmin' => true],
            'items' => ['Metrics', 'Logs', 'Alerts'],
        ])
        ->withLayout('layouts/app')
        ->withHeader('Cache-Control', 'no-store');
}
```

Example template (`views/pages/dashboard.html`):

```html
<h1>Hello, {{ user.name }}</h1>

@if(user.isAdmin)
    <span class="badge">Admin</span>
@endif

<ul>
@foreach(items as item)
    <li>{{ item }}</li>
@endforeach
</ul>
```

### Inline Template Strings

```php
$response = HtmlResponse::template('<p>Hello {{ name ?? "Guest" }}</p>')
    ->with('name', '<script>alert(1)</script>');
// Renders: <p>Hello &lt;script&gt;alert(1)&lt;/script&gt;</p>
```

## Quality

```bash
composer phpstan   # PHPStan Level 9
composer test      # PHPUnit
```

## License

MIT