import { createInertiaApp } from '@inertiajs/react';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import AuthLayout from '@/layouts/auth-layout';
import AccountLayout from '@/layouts/studio/account-layout';
import SecureAccountLayout from '@/layouts/studio/secure-account-layout';
import StudioLayout from '@/layouts/studio-layout';
import ThemedLayout from '@/layouts/themed-layout';
import { installHistoryGuard } from '@/lib/saving/history-guard';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

// Before Inertia starts, so an editor can stop Back with unsaved changes.
installHistoryGuard();

void createInertiaApp({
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
            <TooltipProvider delayDuration={0}>
                {app}
                <Toaster />
            </TooltipProvider>
        );
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on load...
initializeTheme();
