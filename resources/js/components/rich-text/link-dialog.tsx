import type { Editor } from '@tiptap/react';
import { useId, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    DialogCheckbox,
    DialogTextField,
    EditorDialog,
    EditorDialogForm,
    focusFirst,
} from './editor-dialog';
import { normalizeLinkUrl } from './link-utils';

type LinkDialogProps = {
    editor: Editor;
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

export function LinkDialog({ editor, open, onOpenChange }: LinkDialogProps) {
    return (
        <EditorDialog editor={editor} open={open} onOpenChange={onOpenChange}>
            <LinkForm editor={editor} onClose={() => onOpenChange(false)} />
        </EditorDialog>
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
    const [hrefError, setHrefError] = useState<string | null>(null);
    const [textError, setTextError] = useState<string | null>(null);

    function submit() {
        const url = normalizeLinkUrl(href);
        const missingText = existing.needsText && text.trim() === '';

        setTextError(
            missingText ? 'Enter the words people should click.' : null,
        );
        setHrefError(
            url === null
                ? 'Enter a web address such as https://example.com, or an email address.'
                : null,
        );

        if (url === null || missingText) {
            focusFirst([
                missingText && `${id}-text`,
                url === null && `${id}-href`,
            ]);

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
        <EditorDialogForm
            title={existing.isLink ? 'Change link' : 'Add a link'}
            description="Link to a web page or an email address."
            submitLabel="Save link"
            onSubmit={submit}
            onCancel={onClose}
            extraAction={
                existing.isLink ? (
                    <Button
                        type="button"
                        variant="outline"
                        size="lg"
                        className="h-11"
                        onClick={remove}
                    >
                        Remove link
                    </Button>
                ) : undefined
            }
        >
            {existing.needsText && (
                <DialogTextField
                    id={`${id}-text`}
                    label="Words to show"
                    error={textError}
                    value={text}
                    onChange={(event) => setText(event.target.value)}
                    autoFocus
                />
            )}

            <DialogTextField
                id={`${id}-href`}
                label="Web address or email"
                error={hrefError}
                value={href}
                onChange={(event) => setHref(event.target.value)}
                placeholder="https://example.com"
                inputMode="url"
                autoCapitalize="none"
                spellCheck={false}
                autoFocus={!existing.needsText}
            />

            <DialogCheckbox
                id={`${id}-new-tab`}
                label="Open in a new tab"
                checked={newTab}
                onCheckedChange={setNewTab}
            />
        </EditorDialogForm>
    );
}
