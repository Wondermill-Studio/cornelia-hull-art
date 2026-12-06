<?php

namespace Tests\Feature\Catalog;

use App\Models\Artwork;
use App\Models\Page;
use App\Rules\RichTextMaxLength;
use App\Support\RichText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RichTextStorageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function hostile(): array
    {
        return [
            'script' => ['<p>Hi</p><script>alert(1)</script>'],
            'event handler' => ['<p onclick="steal()">Hi</p><img src="https://x.test/a.jpg" onerror="steal()">'],
            'javascript link' => ['<a href="javascript:steal()">go</a>'],
            'data image' => ['<img src="data:text/html;base64,PHNjcmlwdD4=">'],
            'iframe and style' => ['<iframe src="https://evil.test"></iframe><style>*{display:none}</style><p>ok</p>'],
            'scheme-relative link' => ['<a href="//evil.test/x">go</a>'],
            'svg' => ['<svg onload="steal()"><script>1</script></svg>'],
        ];
    }

    #[DataProvider('hostile')]
    public function test_hostile_markup_never_reaches_the_database_through_an_artwork(string $html): void
    {
        $artwork = Artwork::create(['title' => 'x', 'description' => $html]);

        $stored = (string) DB::table('artworks')->where('id', $artwork->id)->value('description');

        $this->assertSame(RichText::clean($html, pictures: false), $stored);
        $this->assertStringNotContainsString('<script', $stored);
        $this->assertStringNotContainsString('<iframe', $stored);
        $this->assertStringNotContainsString('<style', $stored);
        $this->assertStringNotContainsString('<svg', $stored);
        $this->assertStringNotContainsString('onerror', $stored);
        $this->assertStringNotContainsString('onclick', $stored);
        $this->assertStringNotContainsString('onload', $stored);
        $this->assertStringNotContainsString('javascript:', $stored);
        $this->assertStringNotContainsString('data:', $stored);
        $this->assertStringNotContainsString('href="//', $stored);
    }

    #[DataProvider('hostile')]
    public function test_hostile_markup_never_reaches_the_database_through_a_page(string $html): void
    {
        $page = Page::create(['title' => 'x', 'body' => $html]);

        $stored = (string) DB::table('pages')->where('id', $page->id)->value('body');

        // A new page has no photographs of its own, so no picture can stay.
        $this->assertSame(RichText::clean($html, pictures: false, photos: []), $stored);
        $this->assertStringNotContainsString('<script', $stored);
        $this->assertStringNotContainsString('javascript:', $stored);
        $this->assertStringNotContainsString('onerror', $stored);
        $this->assertStringNotContainsString('data:', $stored);
    }

    public function test_a_page_body_keeps_no_pictures_by_address(): void
    {
        // A page's pictures are its own photographs, placed by number
        // (tests/Feature/Studio/PagePicturesTest.php); never an address.
        $html = '<p>Before</p><p><img src="/storage/pictures/a.webp" alt="A stone" width="10" height="20"></p><p>After</p>';
        $page = Page::create(['title' => 'x', 'body' => $html]);

        $this->assertSame('<p>Before</p><p></p><p>After</p>', DB::table('pages')->where('id', $page->id)->value('body'));
    }

    public function test_an_artwork_description_keeps_no_pictures_by_address(): void
    {
        // Its editor offers no pictures, and every image the site shows comes
        // from the photo publisher: an address in the text is never kept.
        foreach (['/storage/pictures/a.webp', 'https://elsewhere.example/a.jpg'] as $address) {
            $artwork = Artwork::create(['title' => 'x', 'description' => '<p>Before</p><p><img src="'.$address.'" alt="A stone" width="10" height="20"></p><p>After</p>']);

            $this->assertSame('<p>Before</p><p></p><p>After</p>', DB::table('artworks')->where('id', $artwork->id)->value('description'), $address);
        }
    }

    public function test_every_way_of_writing_goes_through_the_cast(): void
    {
        $dirty = '<p>ok</p><script>bad()</script>';

        $artwork = Artwork::factory()->create(['description' => $dirty]);
        $this->assertSame('<p>ok</p>', $artwork->description, 'create');

        $artwork->description = $dirty.'<p>more</p>';
        $artwork->save();
        $this->assertSame('<p>ok</p><p>more</p>', (string) $artwork->fresh()->description, 'assign and save');

        $artwork->update(['description' => $dirty]);
        $this->assertSame('<p>ok</p>', (string) $artwork->fresh()->description, 'update');

        $artwork->fill(['description' => $dirty])->save();
        $this->assertSame('<p>ok</p>', (string) $artwork->fresh()->description, 'fill');

        $page = Page::factory()->create();
        $page->forceFill(['body' => $dirty])->save();
        $this->assertSame('<p>ok</p>', (string) $page->fresh()->body, 'forceFill');
    }

    public function test_stored_text_is_stable_when_saved_again_unchanged(): void
    {
        $html = '<h2>Title</h2><p>A <strong>bold</strong> and <em>soft</em> word, <a href="https://example.com/" target="_blank" rel="noopener noreferrer">a link</a>.</p><ul><li>one</li></ul><blockquote>q</blockquote><p><img src="https://example.com/a.jpg" alt="a" width="10" height="20"></p>';
        $page = Page::create(['title' => 'x', 'body' => $html]);
        $first = $page->fresh()->body;

        $page = Page::findOrFail($page->id);
        $page->body = $first;
        $page->save();
        $page->body = $page->body;

        $this->assertSame($first, Page::findOrFail($page->id)->body);
        $this->assertSame($first, RichText::clean($first));
        $this->assertSame(0, Page::findOrFail($page->id)->lock_version, 'an unchanged save is not a change');
    }

    public function test_null_stays_null_and_blank_is_stored_empty(): void
    {
        $this->assertNull(Page::create(['title' => 'a', 'body' => null])->fresh()->body);
        $this->assertSame('', Page::create(['title' => 'b', 'body' => '  '])->fresh()->body);
    }

    public function test_the_length_rule_counts_text_without_markup(): void
    {
        $rule = ['body' => [new RichTextMaxLength(10)]];

        $fine = '<p><strong>0123456789</strong></p>';
        $this->assertTrue(Validator::make(['body' => $fine], $rule)->passes(), 'exactly at the limit, tags not counted');

        $over = '<p>0123456789<em>X</em></p>';
        $this->assertTrue(Validator::make(['body' => $over], $rule)->fails());
        $this->assertSame('The body must not be longer than 10 characters.', Validator::make(['body' => $over], $rule)->errors()->first('body'));
    }

    public function test_the_length_rule_ignores_what_the_sanitizer_removes_and_counts_entities_once(): void
    {
        $rule = ['body' => [new RichTextMaxLength(5)]];

        $this->assertTrue(Validator::make(['body' => '<p>abc</p><script>'.str_repeat('x', 500).'</script>'], $rule)->passes());
        $this->assertTrue(Validator::make(['body' => '<p>a&amp;b!!</p>'], $rule)->passes(), '&amp; is one character');
        $this->assertTrue(Validator::make(['body' => '<p>a&amp;b!!!</p>'], $rule)->fails());
        $this->assertTrue(Validator::make(['body' => '<p>&lt;b&gt;ab</p>'], $rule)->passes(), 'typed angle brackets are characters');
        $this->assertTrue(Validator::make(['body' => '<p>ÄÖÜéü</p>'], $rule)->passes(), 'characters, not bytes');
        $this->assertTrue(Validator::make(['body' => '<p>  abcde  </p>'], $rule)->passes(), 'surrounding space is not counted');
    }

    public function test_the_length_rule_cannot_be_dodged_with_hostile_input(): void
    {
        $rule = ['body' => [new RichTextMaxLength(20)]];

        $this->assertTrue(Validator::make(['body' => '<p>'.str_repeat('a', 21).'</p>'], $rule)->fails());
        $this->assertTrue(Validator::make(['body' => '<p>'.str_repeat('&lt;', 21).'</p>'], $rule)->fails(), 'entities count once each');
        $this->assertTrue(Validator::make(['body' => ['<p>a</p>']], $rule)->fails(), 'not text');
        $this->assertTrue(Validator::make(['body' => null], $rule)->passes(), 'empty is the required rule\'s business');
    }

    public function test_the_length_rule_sees_all_of_a_long_text(): void
    {
        $rule = ['body' => [new RichTextMaxLength(25_000)]];

        $this->assertTrue(Validator::make(['body' => '<p>'.str_repeat('a', 25_000).'</p>'], $rule)->passes());
        $this->assertTrue(Validator::make(['body' => '<p>'.str_repeat('a', 25_001).'</p>'], $rule)->fails(), 'beyond the sanitizer\'s old 20,000-byte cut');
        $this->assertSame(30_000, RichTextMaxLength::plainTextLength('<p>'.str_repeat('b', 30_000).'</p>'));
    }

    public function test_plain_text_length_helper(): void
    {
        $this->assertSame(0, RichTextMaxLength::plainTextLength(null));
        $this->assertSame(0, RichTextMaxLength::plainTextLength('<p></p>'));
        $this->assertSame(2, RichTextMaxLength::plainTextLength('<p>a<br>b<img src="https://x.test/i.png" alt="zzzzzz"> </p>'));
    }
}
