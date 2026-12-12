import type { CSSProperties } from 'react';

/** The marks a line of phrases may be written with: " • ", " · " or " | ". */
const between = /\s+([•·|])\s+/;

/*
 * How wide the whole line is taken to be, in ems of its own type, for
 * each character of it: a little more than the widest of the five themes
 * sets the hero's tagline (measured at 0.83 to 0.89, with its spacing).
 */
const EM_PER_CHARACTER = 0.92;

/**
 * A line of short phrases with a mark between them, such as the tagline
 * "Tiny treasures • Gathered wonders • Wild enchantment". Where the whole
 * line fits it is one line, as written. Where it does not, the phrases
 * stand one under another without the marks: a phrase is never broken in
 * the middle, and no mark is left at the end of a line. The words are the
 * same either way.
 *
 * The choice is the stylesheet's (`.phrase-line`, app.css), from the width
 * of the nearest container: give the parent `@container` and its full
 * width. Text without such a mark is returned as it is.
 */
export function PhraseLine({ text }: { text: string }) {
    const parts = text.split(between);

    if (parts.length < 3) {
        return <>{text}</>;
    }

    return (
        <span
            className="phrase-line"
            style={
                {
                    '--phrase-fit': `${Math.ceil(text.length * EM_PER_CHARACTER)}em`,
                } as CSSProperties
            }
        >
            {parts.map((part, index) =>
                // Odd places hold the marks the text was split at.
                index % 2 === 1 ? null : (
                    <span key={index} className="phrase-line__phrase">
                        {index > 0 && (
                            <span
                                aria-hidden="true"
                                className="phrase-line__mark"
                            >
                                {` ${parts[index - 1]} `}
                            </span>
                        )}
                        {part}
                    </span>
                ),
            )}
        </span>
    );
}
