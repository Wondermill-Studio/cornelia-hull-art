<?php

namespace Tests\Unit;

use App\Support\RichText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RichTextTest extends TestCase
{
    public function test_null_and_blank_input_become_an_empty_string(): void
    {
        $this->assertSame('', RichText::clean(null));
        $this->assertSame('', RichText::clean(''));
        $this->assertSame('', RichText::clean("  \n "));
    }

    #[DataProvider('allowedMarkup')]
    public function test_allowed_markup_survives(string $html, ?string $expected = null): void
    {
        $this->assertSame($expected ?? $html, RichText::clean($html));
    }

    /**
     * @return array<string, array{string, 1?: string}>
     */
    public static function allowedMarkup(): array
    {
        return [
            'paragraph with inline formatting' => ['<p>Plain <strong>bold</strong> and <em>italic</em></p>'],
            'line break' => ['<p>One<br>Two</p>', '<p>One<br />Two</p>'],
            'headings' => ['<h2>Title</h2><h3>Subtitle</h3>'],
            'bullet list' => ['<ul><li><p>One</p></li><li><p>Two</p></li></ul>'],
            'ordered list' => ['<ol><li><p>One</p></li><li><p>Two</p></li></ol>'],
            'blockquote' => ['<blockquote><p>Quoted</p></blockquote>'],
            'relative image' => ['<img src="/storage/a.jpg" alt="A painting" width="800" height="600">', '<img src="/storage/a.jpg" alt="A painting" width="800" height="600" />'],
            'https image' => ['<img src="https://example.com/a.jpg" alt="A painting">', '<img src="https://example.com/a.jpg" alt="A painting" />'],
        ];
    }

    /**
     * Captured from the editor in a browser with every feature used: headings,
     * bold inside italic, a hard line break, an empty line, a link opening in
     * a new tab, an email link, a nested list, a numbered list, a quote and a
     * stored picture. Only the encoding may change, never the elements.
     */
    public function test_everything_the_editor_produces_survives(): void
    {
        $editor = '<h2>Title</h2><h3>Sub</h3><p>Plain <strong>bold<em> both</em></strong><em> italic</em> &amp; &lt;tag&gt; "quotes" café<br>after break</p><p></p>'
            .'<p>After an empty line <a target="_blank" rel="noopener noreferrer" href="https://example.com/a?b=1&amp;c=2">web</a> and <a rel="noopener noreferrer" href="mailto:me@example.com">mail</a></p>'
            .'<ul><li><p>One</p><ul><li><p>Nested</p></li></ul></li><li><p>Two</p></li></ul><ol><li><p>First</p></li><li><p>Second</p></li></ol>'
            .'<blockquote><p>Quoted</p></blockquote><p>Last paragraph</p><img src="/storage/pictures/a.jpg" alt="A boat">';

        $expected = '<h2>Title</h2><h3>Sub</h3><p>Plain <strong>bold<em> both</em></strong><em> italic</em> &amp; &lt;tag&gt; &#34;quotes&#34; café<br />after break</p><p></p>'
            .'<p>After an empty line <a target="_blank" rel="noopener noreferrer" href="https://example.com/a?b&#61;1&amp;c&#61;2">web</a> and <a rel="noopener noreferrer" href="mailto:me&#64;example.com">mail</a></p>'
            .'<ul><li><p>One</p><ul><li><p>Nested</p></li></ul></li><li><p>Two</p></li></ul><ol><li><p>First</p></li><li><p>Second</p></li></ol>'
            .'<blockquote><p>Quoted</p></blockquote><p>Last paragraph</p><img src="/storage/pictures/a.jpg" alt="A boat" />';

        $this->assertSame($expected, RichText::clean($editor));
        $this->assertSame($expected, RichText::clean($expected));
    }

    public function test_decorative_picture_keeps_its_empty_alt(): void
    {
        // A bare `alt` is the same as alt="" in HTML: the picture stays
        // marked as decoration.
        $this->assertSame(
            '<img src="/storage/a.jpg" alt />',
            RichText::clean('<img src="/storage/a.jpg" alt="">'),
        );
    }

    public function test_attributes_the_editor_does_not_offer_are_dropped(): void
    {
        $this->assertSame(
            '<img src="https://example.com/a.jpg" alt="x" />',
            RichText::clean('<img src="https://example.com/a.jpg" alt="x" title="t" class="ProseMirror-selectednode">'),
        );
    }

    public function test_links_keep_href_and_get_a_forced_rel(): void
    {
        $this->assertSame(
            '<p><a href="https://example.com/" rel="noopener noreferrer">x</a></p>',
            RichText::clean('<p><a href="https://example.com/">x</a></p>'),
        );
        $this->assertSame(
            '<p><a href="mailto:hello&#64;example.com" rel="noopener noreferrer">mail</a></p>',
            RichText::clean('<p><a href="mailto:hello@example.com">mail</a></p>'),
        );
    }

    public function test_blank_target_is_kept_and_rel_is_overridden(): void
    {
        $clean = RichText::clean('<a href="http://example.com" target="_blank" rel="opener">x</a>');

        $this->assertStringContainsString('target="_blank"', $clean);
        $this->assertStringContainsString('rel="noopener noreferrer"', $clean);
        $this->assertStringNotContainsString('opener"', str_replace('noopener', '', $clean));
    }

    public function test_other_link_targets_are_removed(): void
    {
        $this->assertStringNotContainsString('target', RichText::clean('<a href="https://example.com" target="_top">x</a>'));
    }

    #[DataProvider('xssPayloads')]
    public function test_xss_payloads_are_removed(string $html, string $forbidden): void
    {
        $clean = RichText::clean($html);

        $this->assertStringNotContainsStringIgnoringCase($forbidden, $clean);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function xssPayloads(): array
    {
        return [
            'script tag' => ['<p>Hi</p><script>alert(1)</script>', 'script'],
            'script content' => ['<script>alert(1)</script>', 'alert'],
            'javascript href' => ['<a href="javascript:alert(1)">x</a>', 'javascript'],
            'mixed-case javascript href' => ['<a href="JaVaScRiPt:alert(1)">x</a>', 'script:'],
            'entity-encoded javascript href' => ['<a href="&#106;avascript:alert(1)">x</a>', 'script:'],
            'whitespace javascript href' => ["<a href=\"java\tscript:alert(1)\">x</a>", 'script:'],
            'data href' => ['<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>', 'data:'],
            'vbscript href' => ['<a href="vbscript:msgbox(1)">x</a>', 'vbscript'],
            'onerror attribute' => ['<img src="/a.jpg" onerror="alert(1)">', 'onerror'],
            'onclick attribute' => ['<p onclick="alert(1)">x</p>', 'onclick'],
            'onmouseover on link' => ['<a href="https://example.com" onmouseover="alert(1)">x</a>', 'onmouseover'],
            'style tag' => ['<style>body{display:none}</style><p>x</p>', 'style'],
            'style attribute' => ['<p style="position:fixed">x</p>', 'style'],
            'iframe' => ['<iframe src="https://evil.example"></iframe>', 'iframe'],
            'object' => ['<object data="https://evil.example"></object>', 'object'],
            'embed' => ['<embed src="https://evil.example">', 'embed'],
            'form' => ['<form action="https://evil.example"><input name="x"></form>', 'form'],
            'svg onload' => ['<svg onload="alert(1)"></svg>', 'onload'],
            'data image' => ['<img src="data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=">', 'data:'],
            'javascript image' => ['<img src="javascript:alert(1)">', 'javascript'],
            'http image' => ['<img src="http://example.com/a.jpg">', 'http://'],
            'blob image (a browser-only upload preview)' => ['<img src="blob:https://example.com/0f3c" alt="x">', 'blob:'],
            'scheme-relative image' => ['<img src="//evil.example/a.jpg" alt="x">', 'evil.example'],
            'non-numeric image size' => ['<img src="/a.jpg" width="100%" height="javascript:1">', 'height'],
            'scheme-relative link' => ['<a href="//evil.example/x">x</a>', 'evil.example'],
            'backslash scheme-relative image' => ['<img src="/\\evil.example/a.jpg" alt="x">', 'evil.example'],
            'class and id' => ['<p class="x" id="y">x</p>', 'class'],
            'broken markup' => ['<scr<script>ipt>alert(1);', '<script'],
        ];
    }

    public function test_text_around_removed_markup_is_kept(): void
    {
        $this->assertSame('<p>Hello</p>', RichText::clean('<p onclick="x()">Hello</p>'));
    }

    public function test_disallowed_but_harmless_elements_keep_their_text(): void
    {
        $clean = RichText::clean('<div><span>Hello</span></div>');

        $this->assertStringContainsString('Hello', $clean);
        $this->assertStringNotContainsString('<div', $clean);
        $this->assertStringNotContainsString('<span', $clean);
    }

    public function test_cleaning_is_idempotent(): void
    {
        $once = RichText::clean('<p>Hi <a href="https://example.com" target="_blank">x</a></p><img src="/a.jpg" alt="a">');

        $this->assertSame($once, RichText::clean($once));
    }

    public function test_long_text_is_never_cut_short(): void
    {
        // The sanitizer's own default silently cut input after 20,000 bytes.
        $html = '<p>'.str_repeat('word ', 30_000).'</p><h2>The end</h2>';

        $clean = RichText::clean($html);

        $this->assertStringEndsWith('<h2>The end</h2>', $clean);
        $this->assertSame(strlen($html), strlen($clean));
    }

    public function test_without_pictures_the_same_cleaning_drops_pictures_only(): void
    {
        $html = '<h2>A</h2><p>Hi <strong>b</strong> <a href="https://example.com" target="_blank">x</a></p><p><img src="/a.jpg" alt="a"></p>';

        $this->assertSame(
            '<h2>A</h2><p>Hi <strong>b</strong> <a href="https://example.com" target="_blank" rel="noopener noreferrer">x</a></p><p></p>',
            RichText::clean($html, pictures: false),
        );
        $this->assertStringContainsString('<img src="/a.jpg" alt="a"', RichText::clean($html));
    }
}
