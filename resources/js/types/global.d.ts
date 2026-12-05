import type { Auth } from '@/types/auth';
import type { SiteTheme } from '@/types/theme';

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
            sidebarOpen: boolean;
            theme: SiteTheme;
            [key: string]: unknown;
        };
    }
}
