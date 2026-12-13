<?php

namespace App\Support;

/**
 * Pictures in rich text (work package 9): a photograph is placed in the text
 * by its number only, as one empty block at the top level of the text:
 *
 *     <p>Words.</p><figure data-photo="12"></figure><p>More words.</p>
 *
 * Never an address, never a file path: the text says which photograph, and
 * App\Pages\PageBodyRenderer decides at the time of showing whether and
 * where it may be seen (the studio's private routes, or the public copy
 * through App\Photos\PhotoPublisher).
 *
 * RichText::clean() calls keep() on what its sanitizer has already let
 * through, so the input here is well formed: attribute values are encoded
 * and text never holds a raw "<". keep() reduces every figure to exactly
 * the form above, or removes it whole (its contents too) when its number is
 * not one of those allowed, is missing or malformed, or when the figure is
 * not at the top level of the text (inside a list, a quote, a paragraph or
 * another figure). The editor (resources/js/components/rich-text/picture-node.ts)
 * writes exactly this form, so a stored text saved again unchanged stays
 * byte for byte the same.
 */
final class PictureNodes
{
    /** One picture, as stored. */
    public const PATTERN = '#<figure data-photo="([1-9][0-9]{0,9})"></figure>#';

    /** Elements that never close (the sanitizer writes them as <br />). */
    private const VOID = ['br', 'img'];

    /**
     * The photographs a stored text places, in the order they appear, each
     * once.
     *
     * @return list<int>
     */
    public static function ids(?string $html): array
    {
        if ($html === null || ! str_contains($html, '<figure')) {
            return [];
        }

        preg_match_all(self::PATTERN, $html, $matches);

        return array_values(array_unique(array_map(intval(...), $matches[1])));
    }

    /**
     * The text in order: strings of HTML between pictures, and the number of
     * each picture.
     *
     * @return list<string|int>
     */
    public static function split(?string $html): array
    {
        if ($html === null || $html === '') {
            return [];
        }

        $parts = preg_split(self::PATTERN, $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $pieces = [];

        foreach ($parts === false ? [$html] : $parts as $index => $part) {
            if ($index % 2 === 1) {
                $pieces[] = (int) $part;
            } elseif ($part !== '') {
                $pieces[] = $part;
            }
        }

        return $pieces;
    }

    /**
     * Sanitized HTML with every figure reduced to the stored form, or
     * removed. With $allowed null, any well-formed number is kept (to read
     * what a text asks for before deciding).
     *
     * @param  list<int>|null  $allowed
     */
    public static function keep(string $sanitized, ?array $allowed): string
    {
        if (! str_contains($sanitized, '<figure')) {
            return $sanitized;
        }

        preg_match_all('#<(/?)([a-z][a-z0-9]*)\b([^>]*)>#i', $sanitized, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $out = '';
        $cursor = 0;
        $depth = 0;
        // While inside a figure: where it began, the depth outside it, and what replaces it.
        $figure = null;

        foreach ($tags as $tag) {
            [$whole, $offset] = $tag[0];
            $closing = $tag[1][0] === '/';
            $name = strtolower($tag[2][0]);
            $attributes = $tag[3][0];

            if (in_array($name, self::VOID, true) || str_ends_with(rtrim($attributes), '/')) {
                continue;
            }

            if (! $closing) {
                if ($name === 'figure' && $figure === null) {
                    $id = preg_match('#^\s*data-photo="([1-9][0-9]{0,9})"\s*$#', $attributes, $match) === 1 ? (int) $match[1] : null;
                    $keep = $depth === 0 && $id !== null && ($allowed === null || in_array($id, $allowed, true));
                    $figure = [
                        'start' => $offset,
                        'depth' => $depth,
                        'replacement' => $keep ? '<figure data-photo="'.$id.'"></figure>' : '',
                    ];
                }

                $depth++;

                continue;
            }

            $depth = max(0, $depth - 1);

            if ($figure !== null && $name === 'figure' && $depth === $figure['depth']) {
                $out .= substr($sanitized, $cursor, $figure['start'] - $cursor).$figure['replacement'];
                $cursor = $offset + strlen($whole);
                $figure = null;
            }
        }

        if ($figure !== null) {
            // Never closed: drop it and everything after it.
            return $out.substr($sanitized, $cursor, $figure['start'] - $cursor);
        }

        return $out.substr($sanitized, $cursor);
    }
}
