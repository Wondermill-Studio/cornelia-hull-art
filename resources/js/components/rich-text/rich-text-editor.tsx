import { EditorContent, useEditor, useEditorState } from '@tiptap/react';
import type { Editor } from '@tiptap/react';
import { useEffect, useId, useRef, useState } from 'react';
import type { CSSProperties } from 'react';
import { cn } from '@/lib/utils';
import { buildExtensions } from './extensions';
import { resolveFeatures } from './features';
import { ImageDialog } from './image-dialog';
import { LinkDialog } from './link-dialog';
import {
    blockIndexOfSelection,
    PicturesContext,
    placePicture,
} from './picture-node';
import { Toolbar } from './toolbar';
import type { RichTextEditorProps } from './types';
import './rich-text.css';

/**
 * The editor's HTML without empty lines at the end. An empty document is ''
 * rather than '<p></p>', and the empty line Tiptap keeps after a final
 * heading, list, quote or picture (so the cursor can get past it) is not
 * saved, even when select-all turned it into an empty heading.
 */
function readHtml(editor: Editor): string {
    return editor.isEmpty
        ? ''
        : editor.getHTML().replace(/(?:<(p|h2|h3)><\/\1>)+$/, '');
}

function CharacterCounter({
    editor,
    id,
    max,
}: {
    editor: Editor;
    id: string;
    max: number;
}) {
    const count = useEditorState({
        editor,
        selector: ({ editor: current }) =>
            current.storage.characterCount.characters(),
    });
    const atLimit = count >= max;

    return (
        <div
            id={id}
            aria-live={atLimit ? 'polite' : 'off'}
            className={cn(
                'border-t border-border px-3 py-2 text-right text-sm',
                atLimit
                    ? 'font-medium text-destructive-foreground'
                    : 'text-muted-foreground',
            )}
        >
            {/* "1,234 of 20,000": large limits read more easily grouped. */}
            {count.toLocaleString('en-GB')} of {max.toLocaleString('en-GB')}{' '}
            characters{atLimit ? ' (limit reached)' : ''}
        </div>
    );
}

/**
 * A simple rich-text editor with a large, labelled toolbar.
 *
 * Controlled through `value` / `onChange` (HTML strings). Pass `name` to also
 * render a hidden input so it works inside a form. Always sanitize the saved
 * HTML on the server with `App\Support\RichText::clean()`.
 */
export function RichTextEditor({
    value,
    onChange,
    features = 'default',
    name,
    id,
    placeholder,
    disabled = false,
    invalid = false,
    minHeight = '12rem',
    maxLength,
    showLabels = true,
    onImageUpload,
    pictures,
    className,
    'aria-label': ariaLabel,
    'aria-labelledby': ariaLabelledBy,
    'aria-describedby': ariaDescribedBy,
}: RichTextEditorProps) {
    const generatedId = useId();
    const editorId = id ?? `${generatedId}-editor`;
    const counterId = `${generatedId}-count`;
    const featureSet = resolveFeatures(features);
    const featureKey = [...featureSet].sort().join(',');

    const [linkOpen, setLinkOpen] = useState(false);
    const [imageOpen, setImageOpen] = useState(false);

    // Refs let the editor, created once, always call the latest handlers.
    const onChangeRef = useRef(onChange);
    const openLinkRef = useRef(() => setLinkOpen(true));
    const syncedValue = useRef(value);

    useEffect(() => {
        onChangeRef.current = onChange;
    }, [onChange]);

    const describedBy =
        [ariaDescribedBy, maxLength !== undefined ? counterId : undefined]
            .filter(Boolean)
            .join(' ') || undefined;

    const attributes: Record<string, string> = {
        id: editorId,
        role: 'textbox',
        'aria-multiline': 'true',
        'aria-invalid': String(invalid),
        'aria-disabled': String(disabled),
        class: 'rich-text rich-text-surface',
    };

    if (ariaLabel) {
        attributes['aria-label'] = ariaLabel;
    }

    if (ariaLabelledBy) {
        attributes['aria-labelledby'] = ariaLabelledBy;
    }

    if (describedBy) {
        attributes['aria-describedby'] = describedBy;
    }

    const editor = useEditor(
        {
            // Never render on the server: the editor needs the DOM.
            immediatelyRender: false,
            // Its unlayered stylesheet would beat the theme; rich-text.css
            // has the parts the editor needs.
            injectCSS: false,
            extensions: buildExtensions({
                features: featureSet,
                placeholder,
                maxLength,
                onLinkShortcut: () => openLinkRef.current(),
            }),
            content: value,
            editable: !disabled,
            editorProps: { attributes },
            onUpdate: ({ editor: current }) => {
                const html = readHtml(current);

                syncedValue.current = html;
                onChangeRef.current?.(html);
            },
        },
        // Extensions are fixed once created, so changing these re-creates it.
        [featureKey, placeholder, maxLength],
    );

    // Follow outside changes to `value` (a form reset, a different record...).
    useEffect(() => {
        if (!editor || value === syncedValue.current) {
            return;
        }

        syncedValue.current = value;

        if (value !== readHtml(editor)) {
            editor.commands.setContent(value, { emitUpdate: false });
        }
    }, [editor, value]);

    useEffect(() => {
        // `false`: do not report this as a content change.
        editor?.setEditable(!disabled, false);
    }, [editor, disabled]);

    // Keep the accessibility attributes on the editable area up to date.
    const attributesKey = JSON.stringify(attributes);

    useEffect(() => {
        editor?.setOptions({
            editorProps: { attributes: JSON.parse(attributesKey) },
        });
    }, [editor, attributesKey]);

    const canPlacePicture = featureSet.has('picture') && Boolean(pictures);
    const canInsertImage =
        canPlacePicture || (featureSet.has('image') && Boolean(onImageUpload));

    const onPictureButton = () => {
        if (!editor || !pictures) {
            return;
        }

        // Where the cursor is now; the picture goes there once it is ready.
        const index = blockIndexOfSelection(editor);
        pictures.onAdd((photo) => {
            if (!editor.isDestroyed) {
                placePicture(editor, index, photo);
            }
        });
    };

    return (
        <div
            data-slot="rich-text-editor"
            data-invalid={invalid || undefined}
            data-disabled={disabled || undefined}
            style={
                {
                    '--rich-text-min-height':
                        typeof minHeight === 'number'
                            ? `${minHeight}px`
                            : minHeight,
                } as CSSProperties
            }
            className={cn(
                'flex w-full flex-col overflow-hidden rounded-md border border-input bg-background text-foreground shadow-xs transition-[color,box-shadow]',
                'focus-within:border-ring focus-within:ring-[3px] focus-within:ring-ring/50',
                'data-[invalid]:border-destructive data-[invalid]:ring-destructive/20 data-[invalid]:focus-within:ring-destructive/30',
                'data-[disabled]:cursor-not-allowed data-[disabled]:opacity-60',
                className,
            )}
        >
            {editor && (
                <Toolbar
                    editor={editor}
                    features={featureSet}
                    disabled={disabled}
                    showLabels={showLabels}
                    canInsertImage={canInsertImage}
                    controls={editorId}
                    onLink={() => setLinkOpen(true)}
                    onImage={
                        canPlacePicture
                            ? onPictureButton
                            : () => setImageOpen(true)
                    }
                />
            )}

            <PicturesContext.Provider value={pictures?.view ?? null}>
                <EditorContent editor={editor} />
            </PicturesContext.Provider>

            {editor && maxLength !== undefined && (
                <CharacterCounter
                    editor={editor}
                    id={counterId}
                    max={maxLength}
                />
            )}

            {name && (
                <input
                    type="hidden"
                    name={name}
                    value={value}
                    disabled={disabled}
                />
            )}

            {editor && featureSet.has('link') && (
                <LinkDialog
                    editor={editor}
                    open={linkOpen && !disabled}
                    onOpenChange={setLinkOpen}
                />
            )}
            {editor && !canPlacePicture && canInsertImage && onImageUpload && (
                <ImageDialog
                    editor={editor}
                    onImageUpload={onImageUpload}
                    open={imageOpen && !disabled}
                    onOpenChange={setImageOpen}
                />
            )}
        </div>
    );
}
