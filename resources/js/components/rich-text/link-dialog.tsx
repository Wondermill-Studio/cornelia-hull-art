import type { Editor } from '@tiptap/react';
import { useId, useState } from 'react';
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
import { normalizeLinkUrl } from './link-utils';

type LinkDialogProps = {
    editor: Editor;
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

export function LinkDialog({ editor, open, onOpenChange }: LinkDialogProps) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                onCloseAutoFocus={(event) => {
                    // Hand focus back to the writing area, not the toolbar.
                    event.preventDefault();
                    editor.commands.focus();
                }}
            >
                <LinkForm editor={editor} onClose={() => onOpenChange(false)} />
            </DialogContent>
        </Dialog>
    );
}

/** Mounted only while the dialog is open, so it starts fresh every time. */
function LinkForm({
    editor,
    onClose,
}: {
    editor: Editor;
    onClose: () => void;
}) {
    const id = useId();
    const [existing] = useState(() => {
        const attributes = editor.getAttributes('link') as {
            href?: string;
            target?: string | null;
        };

        return {
            isLink: editor.isActive('link'),
            href: attributes.href ?? '',
            newTab: attributes.target === '_blank',
            // With nothing selected and no link under the cursor there is no
            // text to attach the link to, so ask for it.
            needsText: editor.state.selection.empty && !editor.isActive('link'),
        };
    });
    const [href, setHref] = useState(existing.href);
    const [text, setText] = useState('');
    const [newTab, setNewTab] = useState(existing.newTab);
    const [error, setError] = useState<string | null>(null);
    const [textError, setTextError] = useState<string | null>(null);

    function submit(event: FormEvent<HTMLFormElement>) {
        // The dialog is portalled, but React events still bubble to any form
        // that contains the editor. Do not submit that one.
        event.preventDefault();
        event.stopPropagation();

        const url = normalizeLinkUrl(href);

        setError(
            url === null
                ? 'Enter a web address such as https://example.com, or an email address.'
                : null,
        );
        setTextError(
            existing.needsText && text.trim() === ''
                ? 'Enter the words people should click.'
                : null,
        );

        if (url === null || (existing.needsText && text.trim() === '')) {
            return;
        }

        const attributes = { href: url, target: newTab ? '_blank' : null };

        if (existing.needsText) {
            editor
                .chain()
                .focus()
                .insertContent({
                    type: 'text',
                    text: text.trim(),
                    marks: [{ type: 'link', attrs: attributes }],
                })
                .run();
        } else {
            editor
                .chain()
                .focus()
                .extendMarkRange('link')
                .setLink(attributes)
                .run();
        }

        onClose();
    }

    function remove() {
        editor.chain().focus().extendMarkRange('link').unsetLink().run();
        onClose();
    }

    return (
        <form onSubmit={submit} className="grid gap-4" noValidate>
            <DialogHeader>
                <DialogTitle>
                    {existing.isLink ? 'Change link' : 'Add a link'}
                </DialogTitle>
                <DialogDescription>
                    Link to a web page or an email address.
                </DialogDescription>
            </DialogHeader>

            {existing.needsText && (
                <div className="grid gap-2">
                    <Label htmlFor={`${id}-text`} className="text-base">
                        Words to show
                    </Label>
                    <Input
                        id={`${id}-text`}
                        className="h-11 text-base"
                        value={text}
                        onChange={(event) => setText(event.target.value)}
                        aria-invalid={textError !== null}
                        aria-describedby={
                            textError ? `${id}-text-error` : undefined
                        }
                        autoComplete="off"
                    />
                    {textError && (
                        <p
                            id={`${id}-text-error`}
                            role="alert"
                            className="text-sm text-destructive"
                        >
                            {textError}
                        </p>
                    )}
                </div>
            )}

            <div className="grid gap-2">
                <Label htmlFor={`${id}-href`} className="text-base">
                    Web address or email
                </Label>
                <Input
                    id={`${id}-href`}
                    className="h-11 text-base"
                    value={href}
                    onChange={(event) => setHref(event.target.value)}
                    placeholder="https://example.com"
                    inputMode="url"
                    autoComplete="off"
                    autoCapitalize="none"
                    spellCheck={false}
                    aria-invalid={error !== null}
                    aria-describedby={error ? `${id}-href-error` : undefined}
                    autoFocus
                />
                {error && (
                    <p
                        id={`${id}-href-error`}
                        role="alert"
                        className="text-sm text-destructive"
                    >
                        {error}
                    </p>
                )}
            </div>

            <div className="flex items-center gap-3">
                <Checkbox
                    id={`${id}-new-tab`}
                    className="size-6"
                    checked={newTab}
                    onCheckedChange={(checked) => setNewTab(checked === true)}
                />
                <Label htmlFor={`${id}-new-tab`} className="text-base">
                    Open in a new tab
                </Label>
            </div>

            <DialogFooter className="gap-2 sm:justify-between">
                {existing.isLink ? (
                    <Button
                        type="button"
                        variant="outline"
                        size="lg"
                        className="h-11"
                        onClick={remove}
                    >
                        Remove link
                    </Button>
                ) : (
                    <span />
                )}
                <div className="flex flex-col-reverse gap-2 sm:flex-row">
                    <Button
                        type="button"
                        variant="ghost"
                        size="lg"
                        className="h-11"
                        onClick={onClose}
                    >
                        Cancel
                    </Button>
                    <Button type="submit" size="lg" className="h-11">
                        Save link
                    </Button>
                </div>
            </DialogFooter>
        </form>
    );
}
