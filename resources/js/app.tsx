import { createInertiaApp } from '@inertiajs/react';
import type { ComponentType } from 'react';
import {
    AppErrorBoundary,
    SignInPageNotLoaded,
    sitePageNotLoaded,
    StudioPageNotLoaded,
} from '@/components/page-problem';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import AuthLayout from '@/layouts/auth-layout';
import AccountLayout from '@/layouts/studio/account-layout';
import SecureAccountLayout from '@/layouts/studio/secure-account-layout';
import StudioLayout from '@/layouts/studio-layout';
import ThemedLayout from '@/layouts/themed-layout';
import { installHistoryGuard } from '@/lib/saving/history-guard';
import { installVisitProblemHandling } from '@/lib/visit-problems';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

// Before Inertia starts, so an editor can stop Back with unsaved changes.
installHistoryGuard();

// A page that cannot be opened, or something that cannot be sent, is said
// in the site's own words and leaves the page as it is.
installVisitProblemHandling();

type PageModule = { default: ComponentType };

// Every page, each fetched when it is first shown. When a page's script
// cannot be fetched (the connection dropped between two pages), a stand-in
// says so in the frame the page would have had
// (components/page-problem.tsx).
//
// No component is defined in this file: the development server would then
// treat it as one that can be refreshed in place, and start the
// application a second time after any change to what it imports.
const pages = import.meta.glob<PageModule>('./pages/**/*.tsx');

void createInertiaApp({
    resolve: async (name) => {
        const load = pages[`./pages/${name}.tsx`];

        if (!load) {
            throw new Error(`Page not found: ${name}`);
        }

        try {
            return (await load()).default;
        } catch (error) {
            // On the server there is no connection to lose: a failure
            // there is a failure, and is reported as one.
            if (typeof window === 'undefined') {
                throw error;
            }

            console.error(error);

            return name.startsWith('site/')
                ? sitePageNotLoaded()
                : name.startsWith('auth/')
                  ? SignInPageNotLoaded
                  : StudioPageNotLoaded;
        }
    },
    // Public pages send their whole title, with the site's name
    // (App\Site\PublicPage); the studio's get the app name added here.
    title: (title, page) =>
        page.component.startsWith('site/') && title
            ? title
            : title
              ? `${title} - ${appName}`
              : appName,
    layout: (name) => {
        switch (true) {
            case name.startsWith('site/'):
                return ThemedLayout;
            case name.startsWith('auth/'):
                return AuthLayout;
            case name === 'studio/secure-account':
                return SecureAccountLayout;
            case name.startsWith('studio/account/'):
                return [StudioLayout, AccountLayout];
            default:
                return StudioLayout;
        }
    },
    strictMode: true,
    withApp(app) {
        return (
            // Around everything: a failure outside every page still ends
            // in words, not a blank window.
            <AppErrorBoundary>
                <TooltipProvider delayDuration={0}>
                    {app}
                    <Toaster />
                </TooltipProvider>
            </AppErrorBoundary>
        );
    },
    // The line across the top while a page loads, in the colour of the
    // page it is drawn on: the public theme's primary, the Studio's own.
    progress: {
        color: 'var(--primary)',
    },
});

// This will set light / dark mode on load...
initializeTheme();
