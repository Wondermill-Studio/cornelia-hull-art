<?php

namespace Tests\Unit\Catalog\Archive;

use App\Catalog\Archive\ArchiveReader;
use App\Catalog\Archive\ArchiveUnreadable;
use App\Catalog\Archive\LedgerFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Catalog\SyntheticArchive;

/**
 * The archive reader over made-up ledgers (no real catalog data is ever in
 * the repository). The files here are a few bytes each, not pictures: the
 * reader never opens an image.
 */
class ArchiveReaderTest extends TestCase
{
    private SyntheticArchive $archive;

    protected function setUp(): void
    {
        parent::setUp();

        $this->archive = new SyntheticArchive;
    }

    protected function tearDown(): void
    {
        $this->archive->cleanUp();

        parent::tearDown();
    }

    public function test_it_reads_pieces_as_the_ledger_states_them(): void
    {
        $this->archive
            ->piece('ART-0001', 'Made-up Pond, with a comma', 'Scenic Rock', 'IMG-0002', [
                'title_status' => 'confirmed',
                'support' => 'stone',
                'subject_tags' => 'lake; pines ;; made-up word',
                'palette_tags' => 'blue;green',
                'notes' => "A note with \"quotes\"\nand a second line.",
            ])
            ->piece('ART-0002', 'Made-up Fox', 'Animal Rock')
            ->photo('IMG-0001', 'ART-0001')
            ->photo('IMG-0002', 'ART-0001', 'reverse')
            ->write();

        $reader = new ArchiveReader($this->archive->root);
        $pieces = $reader->artworks();

        $this->assertSame(['ART-0001', 'ART-0002'], array_keys($pieces));

        $pond = $pieces['ART-0001'];
        $this->assertSame('Made-up Pond, with a comma', $pond->title);
        $this->assertTrue($pond->titleIsConfirmed());
        $this->assertSame('Scenic Rock', $pond->category);
        $this->assertSame('stone', $pond->support);
        $this->assertSame(['lake', 'pines', 'made-up word'], $pond->subjectTags);
        $this->assertSame(['blue', 'green'], $pond->paletteTags);
        $this->assertSame('IMG-0002', $pond->preferredPhotoId);
        $this->assertStringContainsString("\"quotes\"\nand a second line.", $pond->notes);

        // Blank means unknown, and stays blank.
        $this->assertSame('', $pond->medium);
        $this->assertSame('', $pond->dimensions);
        $this->assertSame('', $pond->artworkDate);
        $this->assertFalse($pieces['ART-0002']->titleIsConfirmed());
        $this->assertSame([], $pieces['ART-0002']->subjectTags);
        $this->assertSame([], $reader->problems());
    }

    public function test_the_byte_order_mark_is_not_part_of_the_first_column(): void
    {
        $this->archive->piece('ART-0001', 'Made-up Pond', 'Scenic Rock')->write();

        $this->assertStringStartsWith("\xEF\xBB\xBF", (string) file_get_contents($this->archive->root.'/Catalog/art-catalog.csv'));

        $rows = LedgerFile::rows($this->archive->root.'/Catalog/art-catalog.csv', ['artwork_id']);
        $this->assertSame('ART-0001', $rows[0]['artwork_id']);

        // And a ledger without the mark reads the same.
        file_put_contents($this->archive->root.'/Catalog/plain.csv', "artwork_id,title\nART-0009,Plain\n\n");
        $this->assertSame([['artwork_id' => 'ART-0009', 'title' => 'Plain']], LedgerFile::rows($this->archive->root.'/Catalog/plain.csv'));
    }

    public function test_a_merged_row_is_kept_but_is_not_an_active_piece(): void
    {
        $this->archive
            ->piece('ART-0001', 'Made-up Pond', 'Scenic Rock', '', ['identity_status' => 'confirmed single piece; merged ART-0002'])
            ->piece('ART-0002', 'Made-up Pond Study', 'Scenic Rock', '', ['identity_status' => 'merged into ART-0001'])
            ->write();

        $reader = new ArchiveReader($this->archive->root);

        $this->assertCount(2, $reader->artworks());
        $this->assertSame(['ART-0001'], array_keys($reader->activeArtworks()));
        $this->assertSame('ART-0001', $reader->artworks()['ART-0002']->mergedInto());
        $this->assertNull($reader->artworks()['ART-0001']->mergedInto());
    }

    public function test_it_reads_photographs_their_classes_and_which_pieces_they_show(): void
    {
        $this->archive
            ->piece('ART-0001', 'Made-up Pond', 'Scenic Rock')
            ->piece('ART-0002', 'Made-up Fox', 'Animal Rock')
            ->photo('IMG-0001', 'ART-0001', 'front', 1200, 900, 'Production-Ready')
            ->photo('IMG-0002', ['ART-0001', 'ART-0002'], 'group', 2000, 1000)
            ->photo('IMG-0003', 'ART-0002', 'front', 800, 800, 'Archive/Duplicates')
            ->photo('IMG-0004', [], 'signature', 300, 100, 'Supporting-Assets/Signatures', 'png')
            ->photo('IMG-0005', 'ART-0002', 'angle-02', 4000, 3000, 'Source-Masters')
            ->write();

        $reader = new ArchiveReader($this->archive->root);
        $photos = $reader->photographs();

        $this->assertCount(5, $photos);
        $this->assertTrue($photos['IMG-0001']->isProductionReady());
        $this->assertTrue($photos['IMG-0001']->isDisplayCandidate());
        $this->assertTrue($photos['IMG-0002']->needsRefinement());
        $this->assertTrue($photos['IMG-0003']->isArchived());
        $this->assertFalse($photos['IMG-0003']->isDisplayCandidate());
        $this->assertTrue($photos['IMG-0004']->isSupportingAsset());
        $this->assertTrue($photos['IMG-0005']->isSourceMaster());
        $this->assertFalse($photos['IMG-0005']->isDisplayCandidate());

        $this->assertSame('jpg', $photos['IMG-0001']->extension);
        $this->assertSame('png', $photos['IMG-0004']->extension);
        $this->assertSame(1200, $photos['IMG-0001']->width);
        $this->assertSame(900, $photos['IMG-0001']->height);
        $this->assertSame(hash_file('sha256', (string) $reader->fileOf($photos['IMG-0001'])), $photos['IMG-0001']->sha256);

        $this->assertSame(['IMG-0001', 'IMG-0002'], array_column($reader->photographsOf('ART-0001'), 'id'));
        $this->assertSame(['IMG-0002', 'IMG-0003', 'IMG-0005'], array_column($reader->photographsOf('ART-0002'), 'id'));
        $this->assertSame(['ART-0001', 'ART-0002'], $reader->artworksShownIn('IMG-0002'));
        $this->assertSame([], $reader->artworksShownIn('IMG-0004'));
        $this->assertSame([], $reader->photographsOf('ART-0404'));
    }

    public function test_a_path_is_relative_to_the_archive_and_cannot_leave_it(): void
    {
        $outside = sys_get_temp_dir().'/outside-'.bin2hex(random_bytes(4)).'.jpg';
        file_put_contents($outside, 'outside');

        try {
            $this->archive
                ->piece('ART-0001', 'Made-up Pond', 'Scenic Rock')
                ->photo('IMG-0001', 'ART-0001')
                ->photo('IMG-0002', 'ART-0001', 'side', 900, 700, 'Needs-Refinement', 'jpeg', ['current_path' => 'Needs-Refinement\\windows\\style.jpg'])
                ->photo('IMG-0003', 'ART-0001', 'top', 900, 700, 'Needs-Refinement', 'jpeg', ['file' => 'none', 'current_path' => '../'.basename($outside)])
                ->photo('IMG-0004', 'ART-0001', 'top', 900, 700, 'Needs-Refinement', 'jpeg', ['file' => 'none', 'current_path' => $outside])
                ->photo('IMG-0005', 'ART-0001', 'top', 900, 700, 'Needs-Refinement', 'jpeg', ['file' => 'none'])
                ->write();

            symlink($outside, $this->archive->root.'/Needs-Refinement/link.jpg');
            $this->archive->photo('IMG-0006', 'ART-0001', 'top', 900, 700, 'Needs-Refinement', 'jpeg', ['file' => 'none', 'current_path' => 'Needs-Refinement/link.jpg'])->write();

            $reader = new ArchiveReader($this->archive->root);
            $photos = $reader->photographs();

            $this->assertSame(realpath($this->archive->root).'/Needs-Refinement/img-0001__front.jpg', $reader->fileOf($photos['IMG-0001']));
            $this->assertSame('Needs-Refinement/windows/style.jpg', $photos['IMG-0002']->path, 'Backslashes become forward slashes.');
            $this->assertNull($reader->fileOf($photos['IMG-0003']), 'Not by climbing out.');
            $this->assertNull($reader->fileOf($photos['IMG-0004']), 'Not by an absolute path.');
            $this->assertNull($reader->fileOf($photos['IMG-0005']), 'A file that is not there.');
            $this->assertNull($reader->fileOf($photos['IMG-0006']), 'Not through a link.');
        } finally {
            @unlink($this->archive->root.'/Needs-Refinement/link.jpg');
            @unlink($outside);
        }
    }

    public function test_rows_it_cannot_use_are_counted_not_guessed_at(): void
    {
        $this->archive
            ->piece('ART-0001', 'Made-up Pond', 'Scenic Rock')
            ->piece('ART-0001', 'A second row with the same identifier', 'Scenic Rock')
            ->piece('', 'No identifier', 'Scenic Rock')
            ->piece('PIECE-7', 'Wrong shape', 'Scenic Rock')
            ->photo('IMG-0001', ['ART-0001', 'ART-0999'])
            ->photo('PHOTO-1', 'ART-0001')
            ->write();

        $reader = new ArchiveReader($this->archive->root);

        $this->assertSame(['ART-0001'], array_keys($reader->artworks()));
        $this->assertSame('Made-up Pond', $reader->artworks()['ART-0001']->title, 'The first row stands.');
        $this->assertSame(['IMG-0001'], array_column($reader->photographsOf('ART-0001'), 'id'));

        $this->assertSame([
            'artwork rows repeating an identifier' => 1,
            'artwork rows without a usable identifier' => 2,
            'photograph rows without a usable identifier' => 1,
            'links to a piece or photograph the ledgers do not list' => 2,
        ], $reader->problems());
    }

    public function test_a_missing_archive_or_ledger_is_said_plainly(): void
    {
        try {
            new ArchiveReader($this->archive->root.'/nowhere');
            $this->fail('A missing folder was accepted.');
        } catch (ArchiveUnreadable $unreadable) {
            $this->assertStringContainsString('--archive', $unreadable->getMessage());
        }

        // The Catalog folder is there, the ledgers are not.
        $reader = new ArchiveReader($this->archive->root);

        try {
            $reader->artworks();
            $this->fail('A missing ledger was accepted.');
        } catch (ArchiveUnreadable $unreadable) {
            $this->assertStringContainsString('art-catalog.csv', $unreadable->getMessage());
        }

        file_put_contents($this->archive->root.'/Catalog/art-catalog.csv', "\xEF\xBB\xBF\"title\",\"category\"\r\n\"Made-up\",\"Scenic Rock\"\r\n");

        try {
            $reader->artworks();
            $this->fail('A ledger without its identifier column was accepted.');
        } catch (ArchiveUnreadable $unreadable) {
            $this->assertStringContainsString('artwork_id', $unreadable->getMessage());
            $this->assertStringNotContainsString('Made-up', $unreadable->getMessage(), 'No row contents in an error.');
        }
    }

    public function test_reading_changes_nothing_in_the_archive(): void
    {
        $this->archive
            ->piece('ART-0001', 'Made-up Pond', 'Scenic Rock', 'IMG-0001')
            ->photo('IMG-0001', 'ART-0001')
            ->write();

        $before = $this->archive->fingerprint();

        $reader = new ArchiveReader($this->archive->root);
        $reader->artworks();
        $reader->photographsOf('ART-0001');
        $reader->fileOf($reader->photographs()['IMG-0001']);

        $this->assertSame($before, $this->archive->fingerprint());
    }
}
