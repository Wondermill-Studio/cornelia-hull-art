import type { Editor } from '@tiptap/react';
import { useEffect, useId, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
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
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                onCloseAutoFocus={(event) => {
                    event.preventDefault();
                    editor.commands.focus();
                }}
            >
                <ImageForm
                    editor={editor}
                    onImageUpload={onImageUpload}
                    onClose={() => onOpenChange(false)}
                />
            </DialogContent>
        </Dialog>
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

    async function submit(event: FormEvent<HTMLFormElement>) {
        // Do not submit a form that contains the editor (React events bubble
        // through the dialog portal).
        event.preventDefault();
        event.stopPropagation();

        const missingAlt = !decorative && alt.trim() === '';

        if (file === null) {
            setFileError(fileError ?? 'Choose a picture from your computer.');
        }

        setAltError(
            missingAlt ? 'Describe the picture, or tick the box below.' : null,
        );
        setUploadError(null);

        if (file === null || missingAlt) {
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
            setUploading(false);
        }
    }

    return (
        <form onSubmit={submit} className="grid gap-4" noValidate>
            <DialogHeader>
                <DialogTitle>Add a picture</DialogTitle>
                <DialogDescription>
                    Choose a picture and describe it for people who cannot see
                    it.
                </DialogDescription>
            </DialogHeader>

            <div className="grid gap-2">
                <Label htmlFor={`${id}-file`} className="text-base">
                    Picture
                </Label>
                <Input
                    id={`${id}-file`}
                    type="file"
                    accept={ACCEPTED_TYPES.join(',')}
                    className="h-auto py-2 text-base"
                    disabled={uploading}
                    aria-invalid={fileError !== null}
                    aria-describedby={
                        fileError ? `${id}-file-error` : undefined
                    }
                    onChange={(event) => {
                        const chosen = event.target.files?.[0] ?? null;

                        const valid =
                            chosen !== null &&
                            ACCEPTED_TYPES.includes(chosen.type);

                        setFile(valid ? chosen : null);
                        setFileError(
                            chosen && !valid
                                ? 'That file is not a JPEG, PNG, WebP or GIF picture.'
                                : null,
                        );
                    }}
                />
                {fileError && (
                    <p
                        id={`${id}-file-error`}
                        role="alert"
                        className="text-sm text-destructive"
                    >
                        {fileError}
                    </p>
                )}
            </div>

            <div className="grid gap-2">
                <Label htmlFor={`${id}-alt`} className="text-base">
                    Describe the picture
                </Label>
                <Input
                    id={`${id}-alt`}
                    className="h-11 text-base"
                    value={alt}
                    onChange={(event) => setAlt(event.target.value)}
                    placeholder="For example: a blue boat on a still lake"
                    disabled={decorative || uploading}
                    aria-invalid={altError !== null}
                    aria-describedby={altError ? `${id}-alt-error` : undefined}
                    autoComplete="off"
                />
                {altError && (
                    <p
                        id={`${id}-alt-error`}
                        role="alert"
                        className="text-sm text-destructive"
                    >
                        {altError}
                    </p>
                )}
            </div>

            <div className="flex items-center gap-3">
                <Checkbox
                    id={`${id}-decorative`}
                    className="size-6"
                    checked={decorative}
                    disabled={uploading}
                    onCheckedChange={(checked) => {
                        setDecorative(checked === true);
                        setAltError(null);
                    }}
                />
                <Label htmlFor={`${id}-decorative`} className="text-base">
                    This picture is only decoration
                </Label>
            </div>

            {uploadError && (
                <p role="alert" className="text-sm text-destructive">
                    {uploadError}
                </p>
            )}

            <DialogFooter className="gap-2">
                <Button
                    type="button"
                    variant="ghost"
                    size="lg"
                    className="h-11"
                    onClick={onClose}
                >
                    Cancel
                </Button>
                <Button
                    type="submit"
                    size="lg"
                    className="h-11"
                    disabled={uploading}
                >
                    {uploading && <Spinner aria-label="Uploading" />}
                    {uploading ? 'Uploading...' : 'Add picture'}
                </Button>
            </DialogFooter>
        </form>
    );
}
