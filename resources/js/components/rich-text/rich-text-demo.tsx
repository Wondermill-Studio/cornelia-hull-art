import { useState } from 'react';
import type { ReactNode } from 'react';
import { Label } from '@/components/ui/label';
import { RichTextContent } from './rich-text-content';
import { RichTextEditor } from './rich-text-editor';
import type { RichTextImageUploadResult } from './types';

const SAMPLE = `<h2>Morning on the lake</h2><p>Painted over three mornings in <strong>early autumn</strong>, this piece is about <em>stillness</em>.</p><ul><li><p>Oil on linen</p></li><li><p>60 x 90 cm</p></li></ul><blockquote><p>The water was glass until the first breeze.</p></blockquote>`;

/**
 * Demo only. A real handler POSTs the file to the server and resolves with the
 * stored picture's URL. This one hands back a temporary browser URL (never
 * base64), which is lost on reload.
 */
async function demoImageUpload(file: File): Promise<RichTextImageUploadResult> {
    return { url: URL.createObjectURL(file) };
}

function Field({
    label,
    hint,
    children,
    labelId,
}: {
    label: string;
    hint?: string;
    labelId: string;
    children: ReactNode;
}) {
    return (
        <div className="grid gap-2">
            <Label id={labelId} className="text-base">
                {label}
            </Label>
            {hint && <p className="text-sm text-muted-foreground">{hint}</p>}
            {children}
        </div>
    );
}

/**
 * Every configuration of the editor on one page, for the styleguide:
 * default, minimal, disabled and invalid editors, plus a live RichTextContent
 * preview of what the default editor holds. Not routed anywhere on purpose.
 */
export function RichTextDemo() {
    const [description, setDescription] = useState(SAMPLE);
    const [caption, setCaption] = useState('A <strong>short</strong> caption');
    const [limited, setLimited] = useState('');

    return (
        <div className="grid gap-10">
            <Field
                label="Default editor"
                hint="Headings, bold, italic, lists, quote, link, picture and undo."
                labelId="rich-text-demo-default"
            >
                <RichTextEditor
                    value={description}
                    onChange={setDescription}
                    aria-labelledby="rich-text-demo-default"
                    placeholder="Describe the painting..."
                    onImageUpload={demoImageUpload}
                />
            </Field>

            <Field
                label="Minimal editor"
                hint="Bold, italic and link, for short fields."
                labelId="rich-text-demo-minimal"
            >
                <RichTextEditor
                    features="minimal"
                    value={caption}
                    onChange={setCaption}
                    aria-labelledby="rich-text-demo-minimal"
                    minHeight={96}
                    placeholder="Write a caption..."
                />
            </Field>

            <Field
                label="With a character limit"
                hint="Typing stops at 80 characters. Shown as invalid when empty, for the demo."
                labelId="rich-text-demo-limit"
            >
                <RichTextEditor
                    features="minimal"
                    value={limited}
                    onChange={setLimited}
                    aria-labelledby="rich-text-demo-limit"
                    minHeight={96}
                    maxLength={80}
                    invalid={limited === ''}
                    placeholder="Up to 80 characters"
                />
            </Field>

            <Field label="Disabled editor" labelId="rich-text-demo-disabled">
                <RichTextEditor
                    value="<p>This text cannot be edited.</p>"
                    aria-labelledby="rich-text-demo-disabled"
                    features="minimal"
                    minHeight={80}
                    disabled
                />
            </Field>

            <section
                aria-labelledby="rich-text-demo-preview"
                className="grid gap-3"
            >
                <h3
                    id="rich-text-demo-preview"
                    className="text-base font-medium"
                >
                    Live preview (RichTextContent)
                </h3>
                <p className="text-sm text-muted-foreground">
                    This is how the default editor's text looks on the site. In
                    real use the HTML is sanitized on the server first.
                </p>
                <div className="rounded-md border border-border bg-background p-4">
                    <RichTextContent html={description} />
                </div>
            </section>
        </div>
    );
}
