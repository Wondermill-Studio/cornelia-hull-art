<?php

namespace Tests\Unit\Demo;

use App\Catalog\Archive\ArchiveReader;
use App\Catalog\Archive\CollectionMap;
use App\Catalog\Archive\ViewLabels;
use App\Demo\ArchivePiecePlan;
use App\Demo\ArchiveSelection;
use PHPUnit\Framework\TestCase;
use Tests\Support\Catalog\SyntheticArchive;

/**
 * Which pieces and photographs `demo:catalog` chooses, over made-up
 * ledgers. The files are a few bytes each: choosing reads only the ledgers.
 */
class ArchiveSelectionTest extends TestCase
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

    /**
     * @return array{pieces: list<ArchivePiecePlan>, left_out: array<string, int>, unmapped_categories: array<string, int>}
     */
    private function choose(?int $limit, int $photos = 4): array
    {
        return (new ArchiveSelection(new CollectionMap, new ViewLabels))->choose(new ArchiveReader($this->archive->write()->root), $limit, $photos);
    }

    /**
     * @param  list<ArchivePiecePlan>  $pieces
     */
    private function piece(array $pieces, string $id): ArchivePiecePlan
    {
        foreach ($pieces as $piece) {
            if ($piece->artwork->id === $id) {
                return $piece;
            }
        }

        $this->fail("{$id} was not chosen.");
    }

    public function test_the_preferred_photograph_is_the_cover_then_production_ready_then_the_rest(): void
    {
        $this->archive
            ->piece('ART-0001', 'Made-up Pond', 'Scenic Rock', 'IMG-0003')
            ->photo('IMG-0001', 'ART-0001', 'angle-02')
            ->photo('IMG-0002', 'ART-0001', 'back')
            ->photo('IMG-0003', 'ART-0001', 'three-quarter')
            ->photo('IMG-0004', 'ART-0001', 'front', 900, 700, 'Production-Ready')
            ->photo('IMG-0005', 'ART-0001', 'front');

        $plan = $this->choose(null)['pieces'][0];

        $this->assertSame(['IMG-0003', 'IMG-0004', 'IMG-0002', 'IMG-0001'], array_map(fn ($photo) => $photo->photo->id, $plan->photos));
        $this->assertSame(['Three quarter', 'Front', 'Reverse', 'Angle 2'], array_column($plan->photos, 'label'));
        $this->assertSame(['a production-ready photograph of the same view is used' => 1], $plan->photoSkips);
        $this->assertTrue($plan->has('reverse'));
        $this->assertTrue($plan->has('ready'));
        $this->assertTrue($plan->has('multi'));
    }

    public function test_archived_supporting_master_and_non_web_files_are_passed_over(): void
    {
        $this->archive
            ->piece('ART-0001', 'Made-up Pond', 'Scenic Rock', 'IMG-0001')
            ->photo('IMG-0001', 'ART-0001')
            ->photo('IMG-0002', 'ART-0001', 'front', 900, 700, 'Archive/Duplicates')
            ->photo('IMG-0003', 'ART-0001', 'front', 900, 700, 'Archive/Superseded')
            ->photo('IMG-0004', 'ART-0001', 'signature', 300, 100, 'Supporting-Assets/Signatures')
            ->photo('IMG-0005', 'ART-0001', 'angle-02', 4000, 3000, 'Source-Masters')
            ->photo('IMG-0006', 'ART-0001', 'layers', 4000, 3000, 'Needs-Refinement', 'psd', ['extension' => '.psd'])
            ->photo('IMG-0007', 'ART-0001', 'edited')
            ->photo('IMG-0008', 'ART-0001', 'front', 900, 700, 'Needs-Refinement', 'jpeg', ['sha256' => str_repeat('a', 64)])
            ->photo('IMG-0009', 'ART-0001', 'side', 900, 700, 'Needs-Refinement', 'jpeg', ['sha256' => str_repeat('a', 64)]);

        $plan = $this->choose(null)['pieces'][0];

        $this->assertSame(['IMG-0001', 'IMG-0008'], array_map(fn ($photo) => $photo->photo->id, $plan->photos));
        $this->assertEquals([
            'archived duplicate or superseded shot' => 2,
            'supporting asset' => 1,
            'camera original, not a display photograph' => 1,
            'not a web image' => 1,
            'edited copy of another view' => 1,
            'the same file twice' => 1,
        ], $plan->photoSkips);
    }

    public function test_a_camera_original_is_used_when_the_ledger_prefers_it(): void
    {
        $this->archive
            ->piece('ART-0001', 'Made-up Pond', 'Scenic Rock', 'IMG-0001')
            ->photo('IMG-0001', 'ART-0001', 'front', 4000, 3000, 'Source-Masters');

        $this->assertSame(['IMG-0001'], array_map(fn ($photo) => $photo->photo->id, $this->choose(null)['pieces'][0]->photos));
    }

    public function test_the_limit_of_photographs_keeps_room_for_the_reverse(): void
    {
        $this->archive->piece('ART-0001', 'Made-up Pond', 'Scenic Rock', 'IMG-0001');

        foreach (['front', 'angle-02', 'angle-03', 'angle-04', 'angle-05', 'reverse'] as $index => $view) {
            // The reverse is the last row, and ranked after the front only.
            $this->archive->photo('IMG-000'.($index + 1), 'ART-0001', $view);
        }

        $plan = $this->choose(null, 3)['pieces'][0];
        $this->assertSame(['Front', 'Reverse', 'Angle 2'], array_column($plan->photos, 'label'));
        $this->assertSame(['more than the number of photographs taken for one piece' => 3], $plan->photoSkips);

        $one = $this->choose(null, 1)['pieces'][0];
        $this->assertSame(['Front'], array_column($one->photos, 'label'), 'The cover is never given up.');
    }

    public function test_a_group_photograph_is_used_only_for_a_piece_with_none_of_its_own(): void
    {
        $this->archive
            ->piece('ART-0001', 'Made-up Pond', 'Scenic Rock', 'IMG-0001')
            ->piece('ART-0002', 'Made-up Fox', 'Animal Rock', 'IMG-0002')
            ->photo('IMG-0001', 'ART-0001')
            ->photo('IMG-0002', ['ART-0001', 'ART-0002'], 'group')
            ->photo('IMG-0003', ['ART-0001', 'ART-0002'], 'group-wide');

        $all = $this->choose(null);
        $this->assertSame(['IMG-0001'], array_map(fn ($photo) => $photo->photo->id, $this->piece($all['pieces'], 'ART-0001')->photos));

        $fox = $this->piece($all['pieces'], 'ART-0002');
        $this->assertTrue($fox->groupOnly);
        $this->assertSame(['IMG-0002'], array_map(fn ($photo) => $photo->photo->id, $fox->photos));
        $this->assertSame('Group', $fox->photos[0]->label);

        // A limited selection leaves such a piece out, and says so.
        $limited = $this->choose(5);
        $this->assertSame(['ART-0001'], array_map(fn ($plan) => $plan->artwork->id, $limited['pieces']));
        $this->assertSame(1, $limited['left_out']['shown only in a group photograph (included with --all)']);
    }

    public function test_merged_unmapped_untitled_and_unphotographed_pieces_are_left_out_and_counted(): void
    {
        $this->archive
            ->piece('ART-0001', 'Made-up Pond', 'Scenic Rock', 'IMG-0001')
            ->piece('ART-0002', 'Made-up Study', 'Scenic Rock', '', ['identity_status' => 'merged into ART-0001'])
            ->piece('ART-0003', 'Made-up Sculpture', 'Sculpture', 'IMG-0003')
            ->piece('ART-0004', 'Made-up Carving', 'Sculpture', 'IMG-0004')
            ->piece('ART-0005', '', 'Scenic Rock', 'IMG-0005')
            ->piece('ART-0006', 'Made-up Ghost', 'Scenic Rock')
            ->photo('IMG-0001', 'ART-0001')
            ->photo('IMG-0003', 'ART-0003')
            ->photo('IMG-0004', 'ART-0004')
            ->photo('IMG-0005', 'ART-0005')
            ->photo('IMG-0006', 'ART-0006', 'front', 900, 700, 'Archive/Poor-Shots');

        $chosen = $this->choose(null);

        $this->assertSame(['ART-0001'], array_map(fn ($plan) => $plan->artwork->id, $chosen['pieces']));
        $this->assertEquals([
            'merged into another piece' => 1,
            'category with no collection' => 2,
            'no title' => 1,
            'no photograph that can be shown' => 1,
        ], $chosen['left_out']);
        $this->assertSame(['Sculpture' => 2], $chosen['unmapped_categories']);
    }

    public function test_a_limited_selection_is_spread_across_collections_and_shapes_and_is_always_the_same(): void
    {
        $number = 0;
        $add = function (string $category, int $count, array $special = []) use (&$number): void {
            for ($i = 0; $i < $count; $i++) {
                $number++;
                $id = sprintf('ART-%04d', $number);
                $photo = sprintf('IMG-%04d', $number);
                [$width, $height] = $special[$i]['size'] ?? [1600, 1300];
                $this->archive->piece($id, "Made-up piece {$number}", $category, $photo)
                    ->photo($photo, $id, 'front', $width, $height, $special[$i]['class'] ?? 'Needs-Refinement');

                if ($special[$i]['reverse'] ?? false) {
                    $this->archive->photo(sprintf('IMG-9%03d', $number), $id, 'reverse');
                }
            }
        };

        // 20 stones (ART-0001 to 0020): the ones worth showing are late in the ledger.
        $add('Scenic Rock', 20, [15 => ['reverse' => true], 16 => ['size' => [3000, 900]], 17 => ['size' => [700, 1800]], 18 => ['class' => 'Production-Ready'], 19 => ['size' => [600, 500]]]);
        // 3 painted objects (0021 to 0023) and 10 paintings (0024 to 0033).
        $add('Scenic Object', 3);
        $add('Framed Artwork', 10, [9 => ['size' => [900, 2000]]]);

        $chosen = $this->choose(10);
        $pieces = $chosen['pieces'];
        $ids = array_map(fn ($plan) => $plan->artwork->id, $pieces);

        $this->assertCount(10, $pieces);
        $this->assertSame(['stones' => 5, 'painted-objects' => 2, 'paintings-and-drawings' => 3], array_count_values(array_column($pieces, 'collection')));
        $this->assertSame(23, $chosen['left_out']['outside the chosen subset']);

        // The reverse, production-ready, wide, tall and small stones are all in, ahead of the fifteen plain ones.
        $this->assertSame(['ART-0016', 'ART-0017', 'ART-0018', 'ART-0019', 'ART-0020'], array_slice($ids, 0, 5));
        $this->assertContains('ART-0033', $ids, 'The tall painting.');

        // One featured piece for each collection; the stone is the one with a production-ready photograph.
        $featured = array_values(array_filter($pieces, fn ($plan) => $plan->featured));
        $this->assertCount(3, $featured);
        $this->assertContains('ART-0019', array_map(fn ($plan) => $plan->artwork->id, $featured));

        $this->assertSame($ids, array_map(fn ($plan) => $plan->artwork->id, $this->choose(10)['pieces']), 'The same pieces every time.');

        // A small collection gives its unused share to the others.
        $this->assertSame(['stones' => 17, 'painted-objects' => 3, 'paintings-and-drawings' => 10], array_count_values(array_column($this->choose(30)['pieces'], 'collection')));
        $this->assertCount(33, $this->choose(100)['pieces']);
    }
}
