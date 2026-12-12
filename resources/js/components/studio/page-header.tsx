import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

export type PageHeaderProps = {
    title: string;
    /** One or two short sentences: what this screen is for. */
    description?: ReactNode;
    /** The screen's primary action, e.g. <Button asChild><Link …>Add a piece</Link></Button>. */
    action?: ReactNode;
    /** 1 for a screen's title (default); 2 inside a section such as My account. */
    level?: 1 | 2;
    className?: string;
};

/**
 * The title at the top of a studio screen, with a short description and, if
 * the screen has one, its primary action on the right.
 *
 *     <PageHeader title="Artwork" description="Every piece you have added." />
 */
export function PageHeader({
    title,
    description,
    action,
    level = 1,
    className,
}: PageHeaderProps) {
    const Heading = level === 1 ? 'h1' : 'h2';

    return (
        <div
            data-slot="page-header"
            className={cn(
                'mb-8 flex flex-wrap items-start justify-between gap-x-6 gap-y-4',
                className,
            )}
        >
            <div className="max-w-prose min-w-0 space-y-2">
                <Heading
                    className={cn(
                        'font-semibold tracking-tight text-balance',
                        level === 1 ? 'text-3xl' : 'text-2xl',
                    )}
                >
                    {title}
                </Heading>
                {description && (
                    <p className="text-lg text-muted-foreground">
                        {description}
                    </p>
                )}
            </div>
            {action && <div className="max-w-full shrink-0">{action}</div>}
        </div>
    );
}
