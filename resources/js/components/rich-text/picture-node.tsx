import { Node, NodeViewWrapper, ReactNodeViewRenderer } from '@tiptap/react';
import type { Editor, ReactNodeViewProps } from '@tiptap/react';
import { ImageIcon } from 'lucide-react';
import { createContext, useContext } from 'react';
import type { RichTextPictures } from './types';

/**
 * The `picture` feature: one of the record's own photographs, placed in the
 * text by its number only. Stored as exactly
 *
 *     <figure data-photo="12"></figure>
 *
 * the form App\Support\PictureNodes keeps on the server (anything else in
 * or on the figure is dropped there), so a text saved again unchanged stays
 * the same byte for byte. Never an address: the editor shows the picture
 * through `pictures.view()` (the studio's private routes), the site through
 * App\Pages\PageBodyRenderer.
 *
 * A picture is a block of its own at the top level of the text, never
 * inside a list or a quote (the document allows it only there, and so does
 * the server), so the text around it can be shown in pieces.
 */

/** Where the editor looks up how each photograph looks. */
export const PicturesContext = createContext<RichTextPictures['view'] | null>(
    null,
);

const NUMBER = /^[1-9][0-9]{0,9}$/;

export const PictureNode = Node.create({
    name: 'picture',
    group: 'picture',
    atom: true,
    selectable: true,
    draggable: true,

    addAttributes() {
        return {
            photo: {
                default: null,
                parseHTML: (element) => {
                    const value = element.getAttribute('data-photo') ?? '';

                    return NUMBER.test(value) ? Number(value) : null;
                },
                renderHTML: (attributes) => ({
                    'data-photo': String(attributes.photo),
                }),
            },
        };
    },

    parseHTML() {
        return [
            {
                tag: 'figure[data-photo]',
                getAttrs: (element) =>
                    NUMBER.test(element.getAttribute('data-photo') ?? '')
                        ? null
                        : false,
            },
        ];
    },

    renderHTML({ HTMLAttributes }) {
        return ['figure', { 'data-photo': HTMLAttributes['data-photo'] }];
    },

    addNodeView() {
        return ReactNodeViewRenderer(PictureView);
    },
});

/** The top-level document, where pictures may stand between blocks. */
export const DocumentWithPictures = Node.create({
    name: 'doc',
    topNode: true,
    content: '(block | picture)+',
});

/**
 * Places a picture after the top-level block at `index` (where the cursor
 * was when the Picture button was pressed). An empty line there is taken by
 * the picture instead; an empty line follows a picture at the very end, so
 * writing can carry on below it.
 */
export function placePicture(
    editor: Editor,
    index: number,
    photo: number,
): void {
    const { doc } = editor.state;
    const at = Math.max(0, Math.min(index, doc.childCount - 1));
    let from = 0;

    for (let child = 0; child < at; child++) {
        from += doc.child(child).nodeSize;
    }

    const block = doc.child(at);
    const to = from + block.nodeSize;
    const emptyLine =
        block.type.name === 'paragraph' && block.content.size === 0;
    const last = at === doc.childCount - 1;
    const content = [
        { type: 'picture', attrs: { photo } },
        ...(last ? [{ type: 'paragraph' }] : []),
    ];

    editor
        .chain()
        .insertContentAt(emptyLine ? { from, to } : to, content)
        .run();
}

/** The top-level block where the cursor is. */
export function blockIndexOfSelection(editor: Editor): number {
    return editor.state.selection.$from.index(0);
}

function PictureView({ node, selected }: ReactNodeViewProps) {
    const viewOf = useContext(PicturesContext);
    const photo = Number(node.attrs.photo);
    const view = viewOf?.(photo) ?? null;
    const name = view?.name ?? 'A picture that is not on this page';

    return (
        <NodeViewWrapper
            as="figure"
            data-photo={photo}
            data-slot="rich-text-picture"
            data-selected={selected || undefined}
            className="rich-text-picture"
            data-drag-handle=""
        >
            {view?.src ? (
                <img
                    src={view.src}
                    alt={view.alt}
                    width={view.width}
                    height={view.height}
                    draggable={false}
                />
            ) : (
                <span
                    role="img"
                    aria-label={name}
                    className="rich-text-picture-placeholder"
                    style={
                        view
                            ? {
                                  aspectRatio: `${view.width} / ${view.height}`,
                                  width: `min(100%, ${view.width}px)`,
                              }
                            : undefined
                    }
                >
                    <ImageIcon aria-hidden="true" />
                </span>
            )}
            <span contentEditable={false} className="rich-text-picture-note">
                <span className="font-semibold">{name}</span>
                {view?.note ? ` · ${view.note}` : ''}
            </span>
        </NodeViewWrapper>
    );
}
