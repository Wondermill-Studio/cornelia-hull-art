import type { Auth } from '@/types/auth';
import type { SiteTheme, SiteThemeOption } from '@/types/theme';
import type { FlashToast } from '@/types/ui';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            theme: SiteTheme;
            siteThemes: SiteThemeOption[];
            /**
             * True only on a test site that sends email to listed addresses
             * alone, and only for an owner or administrator
             * (HandleInertiaRequests::tellsOfMailList).
             */
            mailToListedOnly: boolean;
            [key: string]: unknown;
        };
        flashDataType: {
            toast?: FlashToast;
            orderAnswer?: { type: 'success' | 'warning'; message: string };
            requestAnswer?: {
                type: 'success' | 'warning';
                message: string;
                /** A link for her to copy, shown this once. */
                copy?: string;
            };
        };
    }
}
