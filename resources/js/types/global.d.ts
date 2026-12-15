import type { Auth } from '@/types/auth';
import type { SiteTheme, SiteThemeOption } from '@/types/theme';
import type { FlashToast } from '@/types/ui';

declare global {
    interface Window {
        /**
         * The looks a visitor who has chosen none is given, by what their
         * browser asks for (resources/views/app.blade.php). Absent when they
         * have chosen, and where everyone is shown the same.
         */
        siteThemeForDevice?: {
            light: string;
            dark: SiteTheme & { headline: string };
        };
    }
}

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
