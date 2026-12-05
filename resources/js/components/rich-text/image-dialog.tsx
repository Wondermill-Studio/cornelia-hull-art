import type { Editor } from '@tiptap/react';
import { useEffect, useId, useRef, useState } from 'react';
import { Spinner } from '@/components/ui/spinner';
import {
    DialogCheckbox,
    DialogTextField,
    EditorDialog,
    EditorDialogForm,
    focusFirst,
} from './editor-dialog';
import type { RichTextImageUpload } from './types';

const ACCEPTED_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

type ImageDialogProps = {
    editor: Editor;
    onImageUpload: RichTextImageUpload;
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

export function ImageDialog({
    editor,
    onImageUpload,
    open,
    onOpenChange,
}: ImageDialogProps) {
    return (
        <EditorDialog editor={editor} open={open} onOpenChange={onOpenChange}>
            <ImageForm
                editor={editor}
                onImageUpload={onImageUpload}
                onClose={() => onOpenChange(false)}
            />
        </EditorDialog>
    );
}

/** Mounted only while the dialog is open, so it starts fresh every time. */
function ImageForm({
    editor,
    onImageUpload,
    onClose,
}: {
    editor: Editor;
    onImageUpload: RichTextImageUpload;
    onClose: () => void;
}) {
    const id = useId();
    const [file, setFile] = useState<File | null>(null);
    const [alt, setAlt] = useState('');
    const [decorative, setDecorative] = useState(false);
    const [uploading, setUploading] = useState(false);
    const [fileError, setFileError] = useState<string | null>(null);
    const [altError, setAltError] = useState<string | null>(null);
    const [uploadError, setUploadError] = useState<string | null>(null);
    const cancelled = useRef(false);

    useEffect(() => {
        // Ignore an upload that finishes after the dialog was dismissed.
        cancelled.current = false;

        return () => {
            cancelled.current = true;
        };
    }, []);

    async function submit() {
        const missingFile = file === null;
        const missingAlt = !decorative && alt.trim() === '';

        if (missingFile) {
            setFileError(fileError ?? 'Choose a picture from your computer.');
        }

        setAltError(
            missingAlt ? 'Describe the picture, or tick the box below.' : null,
        );
        setUploadError(null);

        if (file === null || missingAlt) {
            focusFirst([
                missingFile && `${id}-file`,
                missingAlt && `${id}-alt`,
            ]);

            return;
        }

        setUploading(true);

        try {
            const result = await onImageUpload(file);

            if (cancelled.current) {
                return;
            }

            editor
                .chain()
                .focus()
                .setImage({
                    src: result.url,
                    alt: decorative ? '' : alt.trim() || result.alt || '',
                })
                .run();
            onClose();
        } catch (error) {
            if (!cancelled.current) {
                setUploadError(
                    error instanceof Error && error.message
                        ? error.message
                        : 'The picture could not be uploaded. Please try again.',
                );
            }
        } finally {
            if (!cancelled.current) {
                setUploading(false);
            }
        }
    }

    return (
        <EditorDialogForm
            title="Add a picture"
            description="Choose a picture and describe it for people who cannot see it."
            submitLabel={
                uploading ? (
                    <>
                        <Spinner aria-hidden="true" />
                        Uploading...
                    </>
                ) : (
                    'Add picture'
                )
            }
            busy={uploading}
            onSubmit={() => void submit()}
            onCancel={onClose}
        >
            <DialogTextField
                id={`${id}-file`}
                label="Picture"
                error={fileError}
                type="file"
                accept={ACCEPTED_TYPES.join(',')}
                className="h-auto py-2"
                disabled={uploading}
                onChange={(event) => {
                    const chosen = event.target.files?.[0] ?? null;
                    const valid =
                        chosen !== null && ACCEPTED_TYPES.includes(chosen.type);

                    setFile(valid ? chosen : null);
                    setFileError(
                        chosen && !valid
                            ? 'That file is not a JPEG, PNG, WebP or GIF picture.'
                            : null,
                    );
                }}
            />

            <DialogTextField
                id={`${id}-alt`}
                label="Describe the picture"
                error={altError}
                value={alt}
                onChange={(event) => setAlt(event.target.value)}
                placeholder="For example: a blue boat on a still lake"
                disabled={decorative || uploading}
            />

            <DialogCheckbox
                id={`${id}-decorative`}
                label="This picture is only decoration"
                checked={decorative}
                disabled={uploading}
                onCheckedChange={(checked) => {
                    setDecorative(checked);
                    setAltError(null);
                }}
            />

            {uploadError && (
                <p role="alert" className="text-sm text-destructive-foreground">
                    {uploadError}
                </p>
            )}
        </EditorDialogForm>
    );
}
