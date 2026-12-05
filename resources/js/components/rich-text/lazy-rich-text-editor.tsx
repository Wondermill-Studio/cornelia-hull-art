import { lazy, Suspense, useSyncExternalStore } from 'react';
import type { RichTextEditorProps } from './types';

const Editor = lazy(() =>
    import('./rich-text-editor').then((module) => ({
        default: module.RichTextEditor,
    })),
);

const subscribe = () => () => {};

/**
 * RichTextEditor with the same props, but its code (Tiptap, about 440 kB) is
 * downloaded only when it is shown. Import it by this path, not from the
 * `@/components/rich-text` index, which loads the editor straight away.
 *
 * Until the code is in, a box of about the editor's size stands in, with the
 * hidden form input already in place. The lazy part is left out on the server
 * and while hydrating: Inertia renders with `renderToString`, which cannot
 * wait for lazy code, and React reports that as an error in the browser.
 */
export function LazyRichTextEditor(props: RichTextEditorProps) {
    const hydrated = useSyncExternalStore(
        subscribe,
        () => true,
        () => false,
    );
    const { minHeight = '12rem', name, value, disabled } = props;
    const placeholder = (
        <div
            className="flex items-center justify-center rounded-md border border-input text-sm text-muted-foreground"
            style={{
                // About the toolbar's height on top of the writing area.
                minHeight: `calc(${typeof minHeight === 'number' ? `${minHeight}px` : minHeight} + 4rem)`,
            }}
        >
            Loading the editor...
            {name && (
                <input
                    type="hidden"
                    name={name}
                    value={value}
                    disabled={disabled}
                />
            )}
        </div>
    );

    if (!hydrated) {
        return placeholder;
    }

    return (
        <Suspense fallback={placeholder}>
            <Editor {...props} />
        </Suspense>
    );
}
