<?php

namespace App\Catalog\Archive;

/**
 * Turns the cataloguers' free-text view names into the labels the site
 * shows beside a photograph ("Front", "Reverse", "Angle 2").
 *
 * The ledger's "reverse" and "back" both become "Reverse", which the
 * archive demo also takes as the reverse side for "Turn it over"
 * (App\Demo\ArchiveDemo; on the site itself the sides are chosen in the
 * studio, D-297, and a label does nothing). Everything else is only tidied: a leading "edited-" is
 * dropped (it says how the file was made, not what it shows), numbered
 * views lose their padding, and other names are written as plain words.
 * The label says nothing the ledger did not.
 */
final class ViewLabels
{
    public const REVERSE = 'Reverse';

    /** @var array<string, string> */
    private const NAMED = [
        'front' => 'Front',
        'reverse' => self::REVERSE,
        'back' => self::REVERSE,
        'detail' => 'Detail',
        'side' => 'Side',
        'top' => 'Top',
        'framed' => 'Framed',
        'group' => 'Group',
        'scale' => 'Scale',
    ];

    /** The label, or null when the view name says nothing about the view. */
    public function labelFor(string $view): ?string
    {
        $view = strtolower(trim($view));
        $view = (string) preg_replace('/^edited(-|$)/', '', $view);
        $view = trim((string) preg_replace('/[\s_-]+/', '-', $view), '-');

        if ($view === '') {
            return null;
        }

        if (isset(self::NAMED[$view])) {
            return self::NAMED[$view];
        }

        if (preg_match('/^alternate(-.*)?$/', $view) === 1) {
            return 'Alternate view';
        }

        if (preg_match('/^(angle|face)-0*(\d+)$/', $view, $found) === 1) {
            return ucfirst($found[1]).' '.$found[2];
        }

        return mb_substr(ucfirst(str_replace('-', ' ', $view)), 0, 100);
    }

    /** Whether the ledger's view name marks an edited copy of another view. */
    public function isEditedCopy(string $view): bool
    {
        return preg_match('/^edited(-|$)/', strtolower(trim($view))) === 1;
    }
}
