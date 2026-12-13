import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';

/** How many characters a note has, as the server counts them. */
export function noteLength(note: string): number {
    return Array.from(note.trim()).length;
}

type NoteFieldProps = {
    id: string;
    /** The words above the box. */
    prompt: string;
    /** For a screen reader, what the note goes with: "Felted animals". */
    about?: string;
    value: string;
    onChange: (value: string) => void;
    /** The most characters the server takes. */
    max: number;
    /** The server's answer, or the page's own, when the note cannot be taken. */
    error?: string;
    rows?: number;
};

/**
 * A buyer's note on something made to order: a few plain words, with how
 * many characters are left said as she writes. The box does not stop her
 * at the limit (a pasted note would be cut without a word); the count
 * says when it is too long, and the server refuses it with a sentence.
 * The note is plain text everywhere: nothing in it is read as markup.
 */
export function NoteField({
    id,
    prompt,
    about,
    value,
    onChange,
    max,
    error,
    rows = 3,
}: NoteFieldProps) {
    const left = max - noteLength(value);

    return (
        <div className="grid gap-1.5">
            <Label htmlFor={id} className="text-small">
                {prompt}
                {about && <span className="sr-only"> ({about})</span>}
            </Label>
            <Textarea
                id={id}
                name="note"
                rows={rows}
                value={value}
                onChange={(event) => onChange(event.target.value)}
                aria-invalid={error || left < 0 ? true : undefined}
                aria-describedby={`${id}-count${error ? ` ${id}-error` : ''}`}
                className="bg-background text-body md:text-body"
            />
            <p
                id={`${id}-count`}
                data-test="note-count"
                // Said when she pauses, not at every letter.
                aria-live="polite"
                className={cn(
                    'text-small',
                    left < 0
                        ? 'font-semibold text-destructive-foreground'
                        : 'text-muted-foreground',
                )}
            >
                {left < 0
                    ? `${-left} ${left === -1 ? 'character' : 'characters'} too many. A note can have up to ${max}.`
                    : `${left} ${left === 1 ? 'character' : 'characters'} left.`}
            </p>
            <p
                id={`${id}-error`}
                role="alert"
                data-test="note-error"
                className="text-body font-semibold text-destructive-foreground"
            >
                {error}
            </p>
        </div>
    );
}
