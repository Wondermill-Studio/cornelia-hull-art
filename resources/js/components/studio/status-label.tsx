import type { LucideIcon } from 'lucide-react';
import { EyeOff, Globe, PencilLine } from 'lucide-react';
import { cn } from '@/lib/utils';

/** App\Enums\ListingStatus and App\Enums\PageStatus values. */
export type StudioStatus = 'draft' | 'published' | 'archived';

const icons: Record<StudioStatus, LucideIcon> = {
    draft: PencilLine,
    published: Globe,
    archived: EyeOff,
};

export type StatusLabelProps = {
    status: StudioStatus;
    /** The words from the server (the enum's label()), e.g. "On the site". */
    label: string;
    className?: string;
};

/**
 * Where a piece or page stands, in words with an icon. Never colour alone:
 * the three states differ in words, icon and fill.
 *
 *     <StatusLabel status={piece.status} label={piece.statusLabel} />
 */
export function StatusLabel({ status, label, className }: StatusLabelProps) {
    const Icon = icons[status];

    return (
        <span
            data-slot="status-label"
            data-status={status}
            className={cn(
                'inline-flex shrink-0 items-center gap-1.5 rounded-full border px-3 py-1 text-sm font-medium whitespace-nowrap',
                status === 'published' &&
                    'border-primary bg-primary text-primary-foreground',
                status === 'draft' && 'border-border bg-muted text-foreground',
                status === 'archived' &&
                    'border-input bg-background text-muted-foreground',
                className,
            )}
        >
            <Icon aria-hidden="true" className="size-4" />
            {label}
        </span>
    );
}
