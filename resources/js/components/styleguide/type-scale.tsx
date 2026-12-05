import type { ReactNode } from 'react';
import { TokenReadout } from '@/components/styleguide/token-readout';

type TypeStyle = {
    name: string;
    /** The utilities to use for this style, listed in full for Tailwind. */
    className: string;
    sample: ReactNode;
};

const styles: TypeStyle[] = [
    {
        name: 'Display',
        className: 'font-heading text-display',
        sample: 'Stillness, painted on stone',
    },
    {
        name: 'Heading 1',
        className: 'font-heading text-h1',
        sample: 'Gallery',
    },
    {
        name: 'Heading 2',
        className: 'font-heading text-h2',
        sample: 'Moose in the Morning Mist',
    },
    {
        name: 'Heading 3',
        className: 'font-heading text-h3',
        sample: 'Painted objects',
    },
    {
        name: 'Heading 4',
        className: 'font-heading text-h4',
        sample: 'Woodland Cascade',
    },
    {
        name: 'Lead quote',
        className: 'font-heading text-lead italic',
        sample: 'A few words from Cornelia about the places and creatures she paints.',
    },
    {
        name: 'Body',
        className: 'text-body',
        sample: 'A framed painting of a bull moose calling through the fog at the forest’s edge.',
    },
    {
        name: 'Body, muted',
        className: 'text-body text-muted-foreground',
        sample: 'An eagle in flight on one face, a bighorn on the rocks of another. Many of the stones hold more than one scene.',
    },
    {
        name: 'Small caps',
        className: 'text-small tracking-caps text-muted-foreground uppercase',
        sample: '106 pieces',
    },
    {
        name: 'Small',
        className: 'text-small text-muted-foreground',
        sample: 'Painted stone · 2 faces',
    },
    {
        name: 'Caption',
        className: 'text-caption text-muted-foreground',
        sample: '© Cornelia Hull',
    },
    {
        name: 'Eyebrow',
        className:
            'text-caption font-semibold tracking-eyebrow text-eyebrow uppercase',
        sample: 'From the worktable',
    },
    {
        name: 'Link',
        className:
            'text-body font-semibold text-link underline-offset-4 hover:underline',
        sample: <a href="#type-scale">View the painting →</a>,
    },
];

const sampleOf = (readout: HTMLElement) =>
    readout.closest('[data-type-row]')?.querySelector('[data-type-sample]') ??
    null;

export function TypeScale() {
    return (
        <ul className="flex flex-col divide-y">
            {styles.map((style) => (
                <li
                    key={style.name}
                    data-type-row
                    className="grid gap-3 py-6 md:grid-cols-[14rem_1fr] md:gap-8"
                >
                    <div className="flex flex-col gap-1 text-small">
                        <span className="font-semibold">{style.name}</span>
                        <code className="font-mono text-caption text-muted-foreground">
                            {style.className}
                        </code>
                        <TokenReadout
                            property="font-family"
                            source={sampleOf}
                            className="text-muted-foreground"
                        />
                    </div>
                    <div data-type-sample className={style.className}>
                        {style.sample}
                    </div>
                </li>
            ))}
        </ul>
    );
}
