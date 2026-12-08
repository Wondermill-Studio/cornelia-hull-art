<?php

namespace Tests\Feature\Shop;

use App\Shop\MadeToOrder\CustomerNotes;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The check a buyer's note passes (plan section 9, D-174): its length,
 * what is taken out of it, and the configured words and phrases, matched
 * on whole words whatever the capitals and accents. The list used here is
 * the test's own, so the test does not depend on what the site lists.
 */
class CustomerNotesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['shop.notes.refused' => ['ass', 'damn*', 'white power', 'crème brûlée', 'hell']]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function accepted(): array
    {
        return [
            'an ordinary request' => ['Blue, please, with a little white on the nose.'],
            'a place that contains a listed word' => ['Please post it to Scunthorpe, near Sussex.'],
            'words that contain a listed word' => ['A classic bass guitar, assorted grasses, and a passing glass.'],
            'a surname that contains one' => ['For Mr Hancock and Ms Dickinson, from the Cassidys.'],
            'a word that begins like one but is not open' => ['Say hello from Helsinki; the shell is lovely.'],
            'the words of a phrase apart' => ['A white sheep, please. More power to you.'],
            'emoji' => ['For my mum 🐖💕 she loves pigs 👩‍👧'],
            'other scripts' => ['Für Jürgen. Señora Núñez. 羊をください。 Спасибо!'],
            'markup, kept as plain text' => ['<b>bold</b> & <script>alert(1)</script>'],
            'several lines' => ["Line one\nLine two\n\nLine four"],
        ];
    }

    #[DataProvider('accepted')]
    public function test_an_ordinary_note_is_taken(string $note): void
    {
        $this->assertNull(CustomerNotes::problem(CustomerNotes::tidy($note)));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refused(): array
    {
        return [
            'the word itself' => ['Make it an ass'],
            'in capitals' => ['MAKE IT AN ASS'],
            'mixed capitals' => ['what an AsS it is'],
            'with punctuation around it' => ['Really? Ass! Yes.'],
            'at the very start and end' => ['ass'],
            'with accents put on it' => ['such an àss'],
            'full-width letters' => ['an ａｓｓ please'],
            'an open pattern, the bare word' => ['damn'],
            'an open pattern, a longer word' => ['how damnable, Damned even'],
            'a phrase' => ['write White Power on it'],
            'a phrase across punctuation' => ['white-power, please'],
            'a phrase across a line end' => ["white\npower"],
            'a listed phrase with accents, typed without' => ['creme brulee on top'],
            'a listed phrase with accents, typed with' => ['CRÈME BRÛLÉE'],
            'beside an emoji' => ['🐖ass🐖'],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_note_with_a_listed_word_is_refused_without_saying_which(string $note): void
    {
        $problem = CustomerNotes::problem(CustomerNotes::tidy($note));

        $this->assertSame(CustomerNotes::REFUSED, $problem);

        foreach (['ass', 'damn', 'white power', 'brûlée', 'hell'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, (string) $problem);
        }
    }

    public function test_a_note_may_be_as_long_as_the_limit_and_no_longer(): void
    {
        $this->assertNull(CustomerNotes::problem(str_repeat('é', CustomerNotes::MAX)));
        $this->assertNull(CustomerNotes::problem(str_repeat('🐖', CustomerNotes::MAX)), 'counted in characters, not bytes');
        $this->assertSame(CustomerNotes::tooLong(), CustomerNotes::problem(str_repeat('é', CustomerNotes::MAX + 1)));
        $this->assertStringContainsString((string) CustomerNotes::MAX, CustomerNotes::tooLong());
    }

    public function test_a_note_is_kept_as_plain_text_with_nothing_invisible_in_it(): void
    {
        $this->assertSame("For my mother.\nBlue, please.", CustomerNotes::tidy("  For my mother.\r\nBlue, please.\x07  "));
        $this->assertSame('a b', CustomerNotes::tidy("a\tb\x00\x1b"), 'control characters go; a tab is a space');
        $this->assertSame('abc', CustomerNotes::tidy("a\u{202E}b\u{2066}c\u{200B}\u{FEFF}"), 'marks that reverse or hide text go');
        $this->assertSame('👩‍👧 नमस्ते', CustomerNotes::tidy('👩‍👧 नमस्ते'), 'the joiners an emoji and some scripts need stay');
        $this->assertSame("a\n\nb", CustomerNotes::tidy("a  \n\n\n\n\nb"));
        $this->assertSame('<b>x</b>', CustomerNotes::tidy('<b>x</b>'), 'not markup: kept as typed, escaped where shown');
        $this->assertNull(CustomerNotes::tidy("  \n\t "));
        $this->assertNull(CustomerNotes::tidy(null));
        $this->assertNull(CustomerNotes::tidy(['an', 'array']));
        $this->assertNull(CustomerNotes::tidy("\xC3\x28 not utf-8"));
    }

    public function test_a_hidden_mark_inside_a_listed_word_does_not_get_it_past(): void
    {
        $this->assertSame(CustomerNotes::REFUSED, CustomerNotes::problem(CustomerNotes::tidy("a\u{200B}ss")));
        $this->assertSame(CustomerNotes::REFUSED, CustomerNotes::problem(CustomerNotes::tidy("a\u{00AD}ss")));
    }

    public function test_an_empty_list_or_a_broken_entry_refuses_nothing(): void
    {
        config(['shop.notes.refused' => []]);
        $this->assertNull(CustomerNotes::problem('ass'));

        config(['shop.notes.refused' => ['', '*', '   ', 42, null, '(unclosed', 'a.c']]);
        $this->assertNull(CustomerNotes::problem('anything at all, abc'));
        $this->assertSame(CustomerNotes::REFUSED, CustomerNotes::problem('say (unclosed here'), 'an entry is words, never an expression');
        $this->assertSame(CustomerNotes::REFUSED, CustomerNotes::problem('a.c'));
    }

    public function test_the_sites_own_list_is_short_and_reads_more_from_the_environment(): void
    {
        $list = require base_path('config/shop.php');

        $this->assertLessThan(40, count($list['notes']['refused']));
        $this->assertContains('nazi*', $list['notes']['refused']);
    }
}
