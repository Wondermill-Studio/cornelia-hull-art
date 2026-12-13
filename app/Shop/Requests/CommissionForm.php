<?php

namespace App\Shop\Requests;

/**
 * The guided form for an individual commission (plan section 9, D-172): a
 * few fixed questions that suit what Cornelia makes, and a free
 * description. The questions are code. There is no form builder, and
 * nothing here is meant to grow into one: a new question is a new line
 * here, a new input on the page and a new row on the studio's screen.
 *
 * Each choice is kept on the request as the words the visitor was shown
 * (`requests.answers`), so a later change to these lists changes nothing
 * that was already asked.
 */
final class CommissionForm
{
    /** What kind of piece: what she is known for, and a way out. */
    public const PIECES = [
        'stone' => 'A painted stone',
        'object' => 'A painted object',
        'painting' => 'A painting or drawing',
        'other' => 'Something else',
    ];

    public const SIZES = [
        'small' => 'Small: fits in a hand',
        'medium' => 'Medium: for a shelf or a desk',
        'large' => 'Large: a piece to stand on its own',
        'unsure' => 'Not sure yet',
    ];

    /** Optional, and only to help her suggest something that fits. */
    public const BUDGETS = [
        'under-100' => 'Under $100',
        '100-250' => '$100 to $250',
        '250-500' => '$250 to $500',
        'over-500' => 'More than $500',
        'unsure' => 'Not sure yet',
    ];

    /** The questions in the order the studio shows their answers, with the studio's name for each. */
    public const ANSWERS = [
        'piece' => 'What kind of piece',
        'subject' => 'What it should show',
        'size' => 'About how big',
        'occasion' => 'For an occasion or a place',
        'needed_by' => 'Needed by',
        'budget' => 'Budget',
    ];

    /**
     * @param  array<string, string>  $choices
     * @return list<array{value: string, label: string}>
     */
    public static function options(array $choices): array
    {
        $options = [];

        foreach ($choices as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }
}
