<?php

namespace Tests\Unit\Catalog\Archive;

use App\Catalog\Archive\CollectionMap;
use App\Catalog\Archive\SubjectMap;
use App\Catalog\Archive\ViewLabels;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The mapping tables of the archive: category to collection, tag to
 * subject, view name to label. All three are inferences, and anything they
 * do not list maps to nothing.
 */
class ArchiveMapsTest extends TestCase
{
    public function test_the_ten_categories_fold_into_the_three_collections(): void
    {
        $map = new CollectionMap;

        foreach (['Scenic Rock', 'Animal Rock', 'Miniature Painted Stone'] as $category) {
            $this->assertSame('stones', $map->collectionFor($category));
        }

        foreach (['Scenic Object', 'Whimsical Object'] as $category) {
            $this->assertSame('painted-objects', $map->collectionFor($category));
        }

        foreach (['Framed Artwork', 'Landscape Artwork', 'Wildlife Artwork', 'Floral Artwork', 'Figurative Artwork'] as $category) {
            $this->assertSame('paintings-and-drawings', $map->collectionFor($category));
        }

        $this->assertSame('stones', $map->collectionFor('  scenic   ROCK '), 'Case and spacing do not matter.');
    }

    public function test_an_unknown_category_maps_to_nothing(): void
    {
        $map = new CollectionMap;

        $this->assertNull($map->collectionFor('Sculpture'));
        $this->assertNull($map->collectionFor('Rock'));
        $this->assertNull($map->collectionFor(''));
    }

    public function test_tags_map_to_subjects_only_where_the_table_says_so(): void
    {
        $map = new SubjectMap;

        $this->assertSame('landscapes', $map->subjectFor('Mountains'));
        $this->assertSame('wildlife', $map->subjectFor('deer'));
        $this->assertSame('animals-and-pets', $map->subjectFor(' cat '));
        $this->assertSame('whimsy', $map->subjectFor('peekaboo'));

        // Not guessed: a word that is not listed, and one close to a listed word.
        $this->assertNull($map->subjectFor('mountainside'));
        $this->assertNull($map->subjectFor('rabbit'));
        $this->assertNull($map->subjectFor(''));
    }

    public function test_a_pieces_tags_give_its_subjects_and_the_tags_left_over(): void
    {
        $result = (new SubjectMap)->subjectsFor(['lake', 'deer', 'pines', 'made-up word', 'rabbit', 'made-up word']);

        $this->assertSame(['landscapes', 'wildlife'], $result['subjects']);
        $this->assertSame(['made-up word', 'rabbit'], $result['unmapped']);
        $this->assertSame(['subjects' => [], 'unmapped' => []], (new SubjectMap)->subjectsFor([]));
    }

    public function test_every_subject_in_the_table_is_one_of_the_sites_four(): void
    {
        $map = new SubjectMap;
        $found = array_unique(array_filter(array_map($map->subjectFor(...), ['lake', 'deer', 'cat', 'peekaboo'])));

        $this->assertEqualsCanonicalizing(['landscapes', 'wildlife', 'animals-and-pets', 'whimsy'], $found);
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function views(): array
    {
        return [
            'front' => ['front', 'Front'],
            'reverse' => ['reverse', 'Reverse'],
            'back is the reverse' => ['back', 'Reverse'],
            'capitals and spaces' => [' Reverse ', 'Reverse'],
            'numbered angle' => ['angle-02', 'Angle 2'],
            'numbered face' => ['face-10', 'Face 10'],
            'alternate with a number' => ['alternate-181', 'Alternate view'],
            'several words' => ['scale-context', 'Scale context'],
            'edited copy of a view' => ['edited-wide', 'Wide'],
            'edited copy of the reverse' => ['edited-reverse', 'Reverse'],
            'edited alone says nothing' => ['edited', null],
            'empty' => ['', null],
        ];
    }

    #[DataProvider('views')]
    public function test_view_names_become_labels(string $view, ?string $label): void
    {
        $this->assertSame($label, (new ViewLabels)->labelFor($view));
    }

    public function test_an_edited_copy_is_recognised(): void
    {
        $labels = new ViewLabels;

        $this->assertTrue($labels->isEditedCopy('edited'));
        $this->assertTrue($labels->isEditedCopy('Edited-Wide'));
        $this->assertFalse($labels->isEditedCopy('front'));
        $this->assertFalse($labels->isEditedCopy('editedness'));
    }
}
