import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from 'sonner';
import type { FlashToast } from '@/types/ui';

/**
 * Whether the server's answer carries words of its own (shown by
 * useFlashToast). A screen that says "done" itself must then stay quiet:
 * the server's words replace its own, as when an email it would call
 * "sent" was withheld.
 */
export function serverSpoke(page: { flash?: { toast?: FlashToast } }): boolean {
    return page.flash?.toast !== undefined;
}

export function useFlashToast(): void {
    useEffect(() => {
        return router.on('flash', (event) => {
            const flash = (event as CustomEvent).detail?.flash;
            const data = flash?.toast as FlashToast | undefined;

            if (!data) {
                return;
            }

            // A warning says something was not done (an email withheld on
            // a test site, App\Support\MailNotSent): it stays long enough
            // to be read in full.
            toast[data.type](
                data.message,
                data.type === 'warning' ? { duration: 20_000 } : undefined,
            );
        });
    }, []);
}
