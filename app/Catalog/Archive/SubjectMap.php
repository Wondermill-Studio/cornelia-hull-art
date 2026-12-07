<?php

namespace App\Catalog\Archive;

/**
 * Which of the site's four subjects a ledger tag stands for
 * (docs/catalog-assessment.md: the tags are free descriptive words and do
 * not map mechanically).
 *
 * A small, explicit table of plain words. It is the steward's inference,
 * not the owner's decision. A tag that is not listed maps to nothing and is
 * reported: an animal that may be wild or a pet, a mood, a place name and
 * the cataloguers' own working words are all left out on purpose.
 */
final class SubjectMap
{
    /**
     * Subject slug to the tags, in lower case, that stand for it.
     *
     * @var array<string, list<string>>
     */
    private const TABLE = [
        'landscapes' => [
            'landscape', 'mountain', 'mountains', 'forest', 'lake', 'river', 'stream', 'creek', 'waterfall',
            'sea', 'waves', 'island', 'meadow', 'prairie', 'grassland', 'desert', 'savanna', 'canyon', 'cliffs',
            'marsh', 'trees', 'pines', 'aspens', 'birches', 'evergreens', 'wildflowers', 'snow', 'sunset',
            'lighthouse',
        ],
        'wildlife' => [
            'wildlife', 'deer', 'stag', 'fawn', 'elk', 'moose', 'bison', 'pronghorn', 'bighorn sheep',
            'mountain goats', 'wolf', 'foxes', 'bears', 'polar bear', 'raccoon', 'squirrel', 'squirrels',
            'skunks', 'owl', 'eagle', 'eagles', 'bald eagle', 'birds', 'zebras', 'giraffes', 'orca', 'seal',
            'sea otter',
        ],
        'animals-and-pets' => [
            'cat', 'kitten', 'kittens', 'dog', 'hound', 'bulldog', 'hen', 'chick', 'cow', 'pig',
        ],
        'whimsy' => [
            'peekaboo', 'smiling face',
        ],
    ];

    /** The subject's slug, or null for a tag the table does not list. */
    public function subjectFor(string $tag): ?string
    {
        $key = strtolower(trim((string) preg_replace('/\s+/', ' ', $tag)));

        foreach (self::TABLE as $subject => $tags) {
            if (in_array($key, $tags, true)) {
                return $subject;
            }
        }

        return null;
    }

    /**
     * The subjects a piece's tags stand for, and the tags that stand for
     * none, each in the order first met.
     *
     * @param  list<string>  $tags
     * @return array{subjects: list<string>, unmapped: list<string>}
     */
    public function subjectsFor(array $tags): array
    {
        $subjects = [];
        $unmapped = [];

        foreach ($tags as $tag) {
            $subject = $this->subjectFor($tag);

            if ($subject === null) {
                $unmapped[] = $tag;
            } elseif (! in_array($subject, $subjects, true)) {
                $subjects[] = $subject;
            }
        }

        return ['subjects' => $subjects, 'unmapped' => array_values(array_unique($unmapped))];
    }
}
