<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\VendedTools\HtmlToMarkdown;

final class CurrentWebFetchMarkdownTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function markup(): iterable
    {
        yield 'literal links in body' => [
            '<p>See [the docs](https://example.test/docs) and &lt;b&gt;.</p>',
            'See \[the docs\](https://example.test/docs) and &lt;b>.',
        ];
        yield 'one line title with punctuation' => [
            "<title>Guide [index]\n_edition_ *one*</title><p>body</p>",
            "# Guide \[index\] \_edition\_ \*one\*\n\nbody",
        ];
        yield 'discarded titles and feed titles' => [
            '<svg><title>icon</title></svg><title>Blog</title><p>body</p><title>Post</title>',
            "# Blog\n\nbody\n\n# Post",
        ];
        yield 'link destinations and descriptions' => [
            "<a href=\"/docs\\path (old)?q=a\\b\" title=\"first\nline [x] &lt;b&gt; &quot;y&quot;\">label [1]</a>",
            '[label \[1\]](/docs/path%20%28old%29?q=a%5Cb "first line \[x\] &lt;b&gt; \"y\"")',
        ];
        yield 'equal link text and destination' => ['<a href="b">b</a>', '[b](b)'];
        yield 'render image with literal alt and escaped URL' => [
            '<img alt="before] (after)" src="pic.png) [end]" title="a &quot;title&quot;">',
            '![before\] \(after)](pic.png%29%20[end] "a \"title\"")',
        ];
        yield 'plain inline image alt before a link' => [
            '<h2><img alt="Wow!" src="regular.png"><a href="/details">details</a></h2>',
            '## Wow\![details](/details)',
        ];
        yield 'data images keep only escaped alt' => [
            '<p><img alt="Read [notes](doc)!" src="data:image/png;base64,AAAA"><a href="guide">guide</a></p>',
            'Read \[notes\]\(doc)\![guide](guide)',
        ];
        yield 'dangerous URL schemes retain only appropriate labels' => [
            "<p><a href=\"\u{2028}ja&#9;vascript:example\">one</a> <a href=\"data:text/plain,example\">two</a>"
                . ' <a href="vbscript:example">three</a><img src="vbscript:example" alt="omit"></p>',
            'one two three',
        ];
        yield 'paragraph markers and inline code' => [
            "<p># heading\n- text<br>2) entry</p><p><code>a\n# b</code></p>",
            "\\# heading\n\\- text  \n2\\) entry\n\n`a # b`",
        ];
        yield 'code fence grows past embedded backticks' => [
            "<pre>```\ncode\n```</pre><p><a href=\"/docs\">docs</a></p>",
            "````\n```\ncode\n```\n````\n\n[docs](/docs)",
        ];
    }

    #[DataProvider('markup')]
    public function testFetchedHtmlPreservesTextAndIntendedFormatting(string $html, string $markdown): void
    {
        self::assertSame($markdown, HtmlToMarkdown::convert($html));
    }
}
