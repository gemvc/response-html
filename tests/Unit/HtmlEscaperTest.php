<?php

declare(strict_types=1);

namespace Gemvc\Response\Html\Tests\Unit;

use Gemvc\Response\Html\HtmlEscaper;
use PHPUnit\Framework\TestCase;

final class HtmlEscaperTest extends TestCase
{
    public function testHtmlEscapesDangerousCharacters(): void
    {
        $input = '<script>alert("xss" & \'test\')</script>';
        $escaped = HtmlEscaper::html($input);

        $this->assertSame(
            '&lt;script&gt;alert(&quot;xss&quot; &amp; &apos;test&apos;)&lt;/script&gt;',
            $escaped
        );
    }

    public function testHtmlHandlesScalarsNullAndStringable(): void
    {
        $stringable = new class () implements \Stringable {
            public function __toString(): string
            {
                return '<b>hi</b>';
            }
        };

        $this->assertSame('', HtmlEscaper::html(null));
        $this->assertSame('true', HtmlEscaper::html(true));
        $this->assertSame('false', HtmlEscaper::html(false));
        $this->assertSame('42', HtmlEscaper::html(42));
        $this->assertSame('3.14', HtmlEscaper::html(3.14));
        $this->assertSame('&lt;b&gt;hi&lt;/b&gt;', HtmlEscaper::html($stringable));
        $this->assertSame('&quot;ok&quot;', HtmlEscaper::attr('"ok"'));
    }

    public function testJsEscapesScriptBreakoutCharacters(): void
    {
        $encoded = HtmlEscaper::js(['html' => '</script><img src=x onerror="alert(1)">']);

        $this->assertStringNotContainsString('</script>', $encoded);
        $this->assertStringContainsString('\u003C\/script\u003E', $encoded);
    }

    public function testUrlSanitizesDangerousSchemes(): void
    {
        $this->assertSame('https://gemvc.de/docs?a=1&amp;b=2', HtmlEscaper::url('https://gemvc.de/docs?a=1&b=2'));
        $this->assertSame('/dashboard/home', HtmlEscaper::url('/dashboard/home'));
        $this->assertSame('#section-1', HtmlEscaper::url('#section-1'));
        $this->assertSame('mailto:hello@gemvc.de', HtmlEscaper::url('mailto:hello@gemvc.de'));
        $this->assertSame('#', HtmlEscaper::url('javascript:alert(1)'));
        $this->assertSame('#', HtmlEscaper::url("  java\tscript:alert(1)"));
        $this->assertSame('#', HtmlEscaper::url('data:text/html,<script>alert(1)</script>'));
        $this->assertSame('#', HtmlEscaper::url('//evil.example/phish'));
    }
}