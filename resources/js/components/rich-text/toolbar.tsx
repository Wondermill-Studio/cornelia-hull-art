import { useEditorState } from '@tiptap/react';
import type { Editor } from '@tiptap/react';
import {
    Bold,
    Heading2,
    Heading3,
    Image as ImageIcon,
    Italic,
    Link as LinkIcon,
    List,
    ListOrdered,
    Quote,
    Redo2,
    Undo2,
} from 'lucide-react';
import { Fragment, useState } from 'react';
import type { KeyboardEvent, ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import type { RichTextFeature } from './types';

type ToolbarProps = {
    editor: Editor;
    features: ReadonlySet<RichTextFeature>;
    disabled: boolean;
    showLabels: boolean;
    canInsertImage: boolean;
    /** Id of the editable area, for aria-controls. */
    controls: string;
    onLink: () => void;
    onImage: () => void;
};

/**
 * 44px targets. The "on" state of a toggle is a filled button. The focus ring
 * is at full strength: the default half-strength ring is under 3:1 against
 * the toolbar in every theme.
 */
const BUTTON_CLASS =
    'h-11 min-w-11 gap-2 px-3 text-base focus-visible:ring-ring focus-visible:ring-offset-muted aria-pressed:bg-primary aria-pressed:text-primary-foreground aria-pressed:hover:bg-primary/90 aria-pressed:hover:text-primary-foreground';

function shortcut(keys: string): string {
    const isMac =
        typeof navigator !== 'undefined' &&
        /Mac|iPhone|iPad/.test(navigator.userAgent);

    return isMac
        ? keys.replace('Mod', '⌘').replace('Shift', '⇧').replace(/\+/g, '')
        : keys.replace('Mod', 'Ctrl');
}

type Item = {
    key: string;
    label: string;
    /** Keyboard shortcut shown in the tooltip, e.g. `Mod+B`. */
    keys?: string;
    icon: ReactNode;
    /** Set for on/off formatting (a toggle button); leave out for actions. */
    pressed?: boolean;
    /** False when the command cannot apply where the cursor is. */
    enabled: boolean;
    run: () => void;
};

/**
 * One toolbar button. With `pressed` it is a toggle button (`aria-pressed`).
 * A plain button rather than Radix Toggle: Toggle's `data-state` is
 * overwritten by the tooltip trigger's own `data-state`, which hid the "on"
 * state.
 */
function ToolbarButton({
    item,
    disabled,
    showLabel,
    tabbable,
    onFocus,
}: {
    item: Item;
    disabled: boolean;
    showLabel: boolean;
    tabbable: boolean;
    onFocus: () => void;
}) {
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <Button
                    type="button"
                    variant="ghost"
                    aria-label={item.label}
                    aria-pressed={item.pressed}
                    disabled={disabled}
                    tabIndex={tabbable ? 0 : -1}
                    onFocus={onFocus}
                    onClick={item.run}
                    // Keep the text selection while clicking a toolbar button.
                    onMouseDown={(event) => event.preventDefault()}
                    className={BUTTON_CLASS}
                >
                    {item.icon}
                    {showLabel && <span>{item.label}</span>}
                </Button>
            </TooltipTrigger>
            <TooltipContent className="text-sm">
                {item.label}
                {item.keys ? ` (${shortcut(item.keys)})` : ''}
            </TooltipContent>
        </Tooltip>
    );
}

/** Arrow keys, Home and End move between the toolbar buttons. */
function handleArrowKeys(event: KeyboardEvent<HTMLDivElement>) {
    const keys = ['ArrowLeft', 'ArrowRight', 'Home', 'End'];

    if (!keys.includes(event.key)) {
        return;
    }

    const buttons = Array.from(
        event.currentTarget.querySelectorAll<HTMLButtonElement>(
            'button:not(:disabled)',
        ),
    );
    const index = buttons.indexOf(document.activeElement as HTMLButtonElement);

    if (index === -1) {
        return;
    }

    const next =
        event.key === 'Home'
            ? 0
            : event.key === 'End'
              ? buttons.length - 1
              : (index +
                    (event.key === 'ArrowRight' ? 1 : -1) +
                    buttons.length) %
                buttons.length;

    event.preventDefault();
    buttons[next].focus();
}

/**
 * The formatting toolbar. Only the features that are on get a button (their
 * commands do not exist otherwise). A button is disabled when its command
 * cannot apply where the cursor is, for example a heading inside a list.
 *
 * Keyboard: one Tab stop for the whole toolbar; arrow keys, Home and End move
 * between buttons (the WAI-ARIA toolbar pattern).
 */
export function Toolbar({
    editor,
    features,
    disabled,
    showLabels,
    canInsertImage,
    controls,
    onLink,
    onImage,
}: ToolbarProps) {
    const has = (feature: RichTextFeature) => features.has(feature);

    // `can()` and `isActive()` are only asked about commands that exist.
    const state = useEditorState({
        editor,
        selector: ({ editor: current }) => {
            const can = () => current.can();

            return {
                h2:
                    has('headings') &&
                    current.isActive('heading', { level: 2 }),
                h3:
                    has('headings') &&
                    current.isActive('heading', { level: 3 }),
                canH2: has('headings') && can().toggleHeading({ level: 2 }),
                canH3: has('headings') && can().toggleHeading({ level: 3 }),
                bold: has('bold') && current.isActive('bold'),
                canBold: has('bold') && can().toggleBold(),
                italic: has('italic') && current.isActive('italic'),
                canItalic: has('italic') && can().toggleItalic(),
                bulletList: has('bulletList') && current.isActive('bulletList'),
                canBulletList: has('bulletList') && can().toggleBulletList(),
                orderedList:
                    has('orderedList') && current.isActive('orderedList'),
                canOrderedList: has('orderedList') && can().toggleOrderedList(),
                blockquote: has('blockquote') && current.isActive('blockquote'),
                canBlockquote: has('blockquote') && can().toggleBlockquote(),
                link: has('link') && current.isActive('link'),
                canUndo: has('undoRedo') && can().undo(),
                canRedo: has('undoRedo') && can().redo(),
            };
        },
    });

    const chain = () => editor.chain().focus();

    const groups: Item[][] = [
        has('headings')
            ? [
                  {
                      key: 'h2',
                      label: 'Heading',
                      icon: <Heading2 />,
                      pressed: state.h2,
                      enabled: state.canH2,
                      run: () => chain().toggleHeading({ level: 2 }).run(),
                  },
                  {
                      key: 'h3',
                      label: 'Subheading',
                      icon: <Heading3 />,
                      pressed: state.h3,
                      enabled: state.canH3,
                      run: () => chain().toggleHeading({ level: 3 }).run(),
                  },
              ]
            : [],
        [
            has('bold') && {
                key: 'bold',
                label: 'Bold',
                keys: 'Mod+B',
                icon: <Bold />,
                pressed: state.bold,
                enabled: state.canBold,
                run: () => chain().toggleBold().run(),
            },
            has('italic') && {
                key: 'italic',
                label: 'Italic',
                keys: 'Mod+I',
                icon: <Italic />,
                pressed: state.italic,
                enabled: state.canItalic,
                run: () => chain().toggleItalic().run(),
            },
        ].filter((item) => item !== false),
        [
            has('bulletList') && {
                key: 'bullets',
                label: 'Bullets',
                icon: <List />,
                pressed: state.bulletList,
                enabled: state.canBulletList,
                run: () => chain().toggleBulletList().run(),
            },
            has('orderedList') && {
                key: 'numbers',
                label: 'Numbers',
                icon: <ListOrdered />,
                pressed: state.orderedList,
                enabled: state.canOrderedList,
                run: () => chain().toggleOrderedList().run(),
            },
            has('blockquote') && {
                key: 'quote',
                label: 'Quote',
                icon: <Quote />,
                pressed: state.blockquote,
                enabled: state.canBlockquote,
                run: () => chain().toggleBlockquote().run(),
            },
        ].filter((item) => item !== false),
        [
            has('link') && {
                key: 'link',
                label: 'Link',
                keys: 'Mod+K',
                icon: <LinkIcon />,
                pressed: state.link,
                enabled: true,
                run: onLink,
            },
            canInsertImage && {
                key: 'image',
                label: 'Picture',
                icon: <ImageIcon />,
                enabled: true,
                run: onImage,
            },
        ].filter((item) => item !== false),
        has('undoRedo')
            ? [
                  {
                      key: 'undo',
                      label: 'Undo',
                      keys: 'Mod+Z',
                      icon: <Undo2 />,
                      enabled: state.canUndo,
                      run: () => chain().undo().run(),
                  },
                  {
                      key: 'redo',
                      label: 'Redo',
                      keys: 'Mod+Shift+Z',
                      icon: <Redo2 />,
                      enabled: state.canRedo,
                      run: () => chain().redo().run(),
                  },
              ]
            : [],
    ].filter((group) => group.length > 0);

    // Roving tab stop: the last focused button, or the first enabled one.
    const [focusKey, setFocusKey] = useState<string | null>(null);
    const enabledKeys = disabled
        ? []
        : groups.flat().flatMap((item) => (item.enabled ? [item.key] : []));
    const tabStop =
        focusKey !== null && enabledKeys.includes(focusKey)
            ? focusKey
            : enabledKeys[0];

    return (
        <TooltipProvider delayDuration={400}>
            <div
                role="toolbar"
                aria-label="Text formatting"
                aria-controls={controls}
                aria-orientation="horizontal"
                onKeyDown={handleArrowKeys}
                className="flex flex-wrap items-center gap-1 border-b border-border bg-muted p-2"
            >
                {groups.map((group, index) => (
                    <Fragment key={group[0].key}>
                        {index > 0 && (
                            <Separator
                                orientation="vertical"
                                // The Separator's own `h-full` would stretch
                                // the toolbar and overlap the text below. On
                                // phones the buttons wrap; dividers only
                                // take room there.
                                className="mx-1 data-[orientation=vertical]:h-7 max-sm:hidden"
                            />
                        )}
                        {group.map((item) => (
                            <ToolbarButton
                                key={item.key}
                                item={item}
                                disabled={disabled || !item.enabled}
                                showLabel={showLabels}
                                tabbable={item.key === tabStop}
                                onFocus={() => setFocusKey(item.key)}
                            />
                        ))}
                    </Fragment>
                ))}
            </div>
        </TooltipProvider>
    );
}
