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
import { Fragment } from 'react';
import type { KeyboardEvent, ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { Toggle } from '@/components/ui/toggle';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';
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

const BUTTON_CLASS = 'h-11 min-w-11 gap-2 px-3 text-base';
const ACTIVE_CLASS =
    'data-[state=on]:bg-primary data-[state=on]:text-primary-foreground data-[state=on]:hover:bg-primary/90 data-[state=on]:hover:text-primary-foreground';

function shortcut(keys: string): string {
    const isMac =
        typeof navigator !== 'undefined' &&
        /Mac|iPhone|iPad/.test(navigator.userAgent);

    return isMac
        ? keys
              .replace('Mod', '\u2318')
              .replace('Shift', '\u21E7')
              .replace(/\+/g, '')
        : keys.replace('Mod', 'Ctrl');
}

function Hint({
    label,
    keys,
    children,
}: {
    label: string;
    keys?: string;
    children: ReactNode;
}) {
    return (
        <Tooltip>
            <TooltipTrigger asChild>{children}</TooltipTrigger>
            <TooltipContent>
                {label}
                {keys ? ` (${shortcut(keys)})` : ''}
            </TooltipContent>
        </Tooltip>
    );
}

type ToggleButtonProps = {
    label: string;
    keys?: string;
    icon: ReactNode;
    pressed: boolean;
    disabled: boolean;
    showLabel: boolean;
    onPress: () => void;
};

function ToggleButton({
    label,
    keys,
    icon,
    pressed,
    disabled,
    showLabel,
    onPress,
}: ToggleButtonProps) {
    return (
        <Hint label={label} keys={keys}>
            <Toggle
                size="lg"
                aria-label={label}
                pressed={pressed}
                disabled={disabled}
                onPressedChange={onPress}
                // Keep the text selection while clicking a toolbar button.
                onMouseDown={(event) => event.preventDefault()}
                className={cn(BUTTON_CLASS, ACTIVE_CLASS)}
            >
                {icon}
                {showLabel && <span>{label}</span>}
            </Toggle>
        </Hint>
    );
}

type ActionButtonProps = Omit<ToggleButtonProps, 'pressed' | 'onPress'> & {
    onClick: () => void;
};

function ActionButton({
    label,
    keys,
    icon,
    disabled,
    showLabel,
    onClick,
}: ActionButtonProps) {
    return (
        <Hint label={label} keys={keys}>
            <Button
                type="button"
                variant="ghost"
                aria-label={label}
                disabled={disabled}
                onClick={onClick}
                onMouseDown={(event) => event.preventDefault()}
                className={BUTTON_CLASS}
            >
                {icon}
                {showLabel && <span>{label}</span>}
            </Button>
        </Hint>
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
    const state = useEditorState({
        editor,
        selector: ({ editor: current }) => ({
            h2: current.isActive('heading', { level: 2 }),
            h3: current.isActive('heading', { level: 3 }),
            bold: current.isActive('bold'),
            italic: current.isActive('italic'),
            bulletList: current.isActive('bulletList'),
            orderedList: current.isActive('orderedList'),
            blockquote: current.isActive('blockquote'),
            link: current.isActive('link'),
            // The undo/redo commands only exist when that feature is on.
            canUndo: features.has('undoRedo') && current.can().undo(),
            canRedo: features.has('undoRedo') && current.can().redo(),
        }),
    });

    const has = (feature: RichTextFeature) => features.has(feature);
    const common = { disabled, showLabel: showLabels };
    const chain = () => editor.chain().focus();

    const groups: ReactNode[][] = [
        has('headings')
            ? [
                  <ToggleButton
                      key="h2"
                      {...common}
                      label="Heading"
                      icon={<Heading2 />}
                      pressed={state.h2}
                      onPress={() => chain().toggleHeading({ level: 2 }).run()}
                  />,
                  <ToggleButton
                      key="h3"
                      {...common}
                      label="Subheading"
                      icon={<Heading3 />}
                      pressed={state.h3}
                      onPress={() => chain().toggleHeading({ level: 3 }).run()}
                  />,
              ]
            : [],
        [
            has('bold') && (
                <ToggleButton
                    key="bold"
                    {...common}
                    label="Bold"
                    keys="Mod+B"
                    icon={<Bold />}
                    pressed={state.bold}
                    onPress={() => chain().toggleBold().run()}
                />
            ),
            has('italic') && (
                <ToggleButton
                    key="italic"
                    {...common}
                    label="Italic"
                    keys="Mod+I"
                    icon={<Italic />}
                    pressed={state.italic}
                    onPress={() => chain().toggleItalic().run()}
                />
            ),
        ],
        [
            has('bulletList') && (
                <ToggleButton
                    key="bullets"
                    {...common}
                    label="Bullets"
                    icon={<List />}
                    pressed={state.bulletList}
                    onPress={() => chain().toggleBulletList().run()}
                />
            ),
            has('orderedList') && (
                <ToggleButton
                    key="numbers"
                    {...common}
                    label="Numbers"
                    icon={<ListOrdered />}
                    pressed={state.orderedList}
                    onPress={() => chain().toggleOrderedList().run()}
                />
            ),
            has('blockquote') && (
                <ToggleButton
                    key="quote"
                    {...common}
                    label="Quote"
                    icon={<Quote />}
                    pressed={state.blockquote}
                    onPress={() => chain().toggleBlockquote().run()}
                />
            ),
        ],
        [
            has('link') && (
                <ToggleButton
                    key="link"
                    {...common}
                    label="Link"
                    keys="Mod+K"
                    icon={<LinkIcon />}
                    pressed={state.link}
                    onPress={onLink}
                />
            ),
            canInsertImage && (
                <ActionButton
                    key="image"
                    {...common}
                    label="Picture"
                    icon={<ImageIcon />}
                    onClick={onImage}
                />
            ),
        ],
        has('undoRedo')
            ? [
                  <ActionButton
                      key="undo"
                      {...common}
                      disabled={disabled || !state.canUndo}
                      label="Undo"
                      keys="Mod+Z"
                      icon={<Undo2 />}
                      onClick={() => chain().undo().run()}
                  />,
                  <ActionButton
                      key="redo"
                      {...common}
                      disabled={disabled || !state.canRedo}
                      label="Redo"
                      keys="Mod+Shift+Z"
                      icon={<Redo2 />}
                      onClick={() => chain().redo().run()}
                  />,
              ]
            : [],
    ]
        .map((group) => group.filter(Boolean))
        .filter((group) => group.length > 0);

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
                    <Fragment key={index}>
                        {index > 0 && (
                            <Separator
                                orientation="vertical"
                                className="mx-1 h-7"
                            />
                        )}
                        {group}
                    </Fragment>
                ))}
            </div>
        </TooltipProvider>
    );
}
