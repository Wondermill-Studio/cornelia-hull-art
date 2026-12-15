import { InfoMark } from '@/components/exhibition/info-mark';
import { focusRing } from '@/components/site/site-link';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import {
    setArtworkLabelsHidden,
    useArtworkLabelsHidden,
} from '@/lib/artwork-labels';
import { cn } from '@/lib/utils';

/**
 * Pressed, the pieces stand without the words under them, and each has a
 * small "i" in its corner that opens them (TilePlacard). One of a row with
 * the gallery's FilterMenus, so it has their size and their two looks; it
 * is not a filter, so it stands beside their group and not in it.
 *
 * Its name stays the same and its state is `aria-pressed`. The tooltip says
 * what pressing it does, which changes, and so is kept from being read out
 * as a description ("Hide…, pressed, Show…").
 */
export function ArtworkLabelsToggle() {
    const hidden = useArtworkLabelsHidden();

    return (
        <TooltipProvider delayDuration={300}>
            <Tooltip>
                <TooltipTrigger asChild>
                    <button
                        type="button"
                        aria-label="Hide artwork labels"
                        aria-describedby={undefined}
                        aria-pressed={hidden}
                        data-test="artwork-labels-toggle"
                        onClick={() => setArtworkLabelsHidden(!hidden)}
                        className={cn(
                            'inline-flex size-11 cursor-pointer items-center justify-center rounded-full transition-colors',
                            focusRing,
                            'outline-offset-2',
                            hidden
                                ? 'bg-primary text-primary-foreground'
                                : 'bg-secondary text-secondary-foreground hover:bg-accent hover:text-accent-foreground',
                        )}
                    >
                        <InfoMark className="size-5.5" />
                    </button>
                </TooltipTrigger>
                <TooltipContent>
                    {hidden ? 'Show artwork labels' : 'Hide artwork labels'}
                </TooltipContent>
            </Tooltip>
        </TooltipProvider>
    );
}
