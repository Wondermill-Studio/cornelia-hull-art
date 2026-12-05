import { Children, isValidElement } from 'react';
import type { ComponentProps } from 'react';
import { cn } from '@/lib/utils';

type MasonryGridProps = ComponentProps<'ul'>;

/**
 * A masonry of whole items in CSS columns: one column in a very narrow
 * space, two on a phone, three from 48rem of available width. The columns
 * follow the width of the grid's container, not the window, so the grid
 * fits a panel or a sidebar too. Items are never split across columns.
 *
 * Each child becomes a list item. Items run down the first column, then
 * the next, so screen reader and tab order go column by column.
 */
export function MasonryGrid({
    className,
    children,
    ...props
}: MasonryGridProps) {
    return (
        <div className="@container">
            <ul
                className={cn(
                    'columns-1 gap-3.5 @xs:columns-2 @3xl:columns-3 @3xl:gap-7',
                    className,
                )}
                {...props}
            >
                {Children.toArray(children).map((child, index) => (
                    <li
                        key={isValidElement(child) ? child.key : index}
                        className="mb-3.5 break-inside-avoid @3xl:mb-7"
                    >
                        {child}
                    </li>
                ))}
            </ul>
        </div>
    );
}
