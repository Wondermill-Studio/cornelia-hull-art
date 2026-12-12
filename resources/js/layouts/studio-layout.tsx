import { router, usePage } from '@inertiajs/react';
import { Menu } from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useState } from 'react';
import {
    PageErrorBoundary,
    StudioPageProblem,
} from '@/components/page-problem';
import { StudioNav } from '@/components/studio/studio-nav';
import { StudioProblemNotice } from '@/components/studio/studio-problem-notice';
import { Toaster } from '@/components/ui/sonner';
import { clearRecoveryForUser } from '@/lib/saving/recovery';
import { logout } from '@/routes';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';

/**
 * The studio's frame (plan section 8), laptop first:
 *
 * - laptop (`lg`, 1024px and up): the menu in a sidebar with words beside
 *   each icon, and the signed-in person's name and role;
 * - tablet (`md`): the menu folds into a narrow rail, words under each icon;
 *   a top bar shows the person;
 * - phone: the top bar has a Menu button that opens the menu over the page.
 *
 * The neutral studio palette with her own light/dark choice, never the
 * public theme (D-008). Pages go in `<main id="main">`, which the skip link
 * targets.
 *
 * A page that fails while being drawn is replaced, inside <main>, by a
 * sentence and the ways on, so the menu stays (D-163); a page that cannot
 * be opened or a form that cannot be sent is said in a notice over the
 * page, which stays as it is (components/studio/studio-problem-notice.tsx).
 */
export default function StudioLayout({ children }: { children: ReactNode }) {
    const page = usePage();
    const { auth, name, mailToListedOnly } = page.props;
    const [menuOpen, setMenuOpen] = useState(false);

    // Close the phone menu once a link in it is followed: as the visit
    // starts, not when it arrives, so that a visit that fails leaves its
    // notice in view and reachable rather than under the menu's veil.
    useEffect(() => {
        const offStart = router.on('start', (event) => {
            const visit = event.detail.visit;

            if (!visit.async && !visit.prefetch) {
                setMenuOpen(false);
            }
        });
        const offNavigate = router.on('navigate', () => setMenuOpen(false));

        return () => {
            offStart();
            offNavigate();
        };
    }, []);

    // Signing out removes this person's recovery data (unsaved changes kept
    // in the browser; plan section 7). On 'start', after any editor on the
    // page has had its say about leaving.
    const userId = auth.user.id;
    useEffect(
        () =>
            router.on('start', (event) => {
                if (event.detail.visit.url.pathname === logout().url) {
                    clearRecoveryForUser(userId);
                }
            }),
        [userId],
    );

    return (
        <div className="flex min-h-svh bg-background text-foreground">
            <a
                href="#main"
                className="sr-only rounded-lg bg-primary px-4 py-3 text-base font-semibold text-primary-foreground focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:ring-[3px] focus:ring-ring focus:outline-none"
            >
                Skip to main content
            </a>

            {/* Laptop sidebar and tablet rail: one menu, two forms. */}
            {/* The column fills the page's height with the sidebar colour;
                the menu inside it stays in view while the page scrolls. */}
            {/* Only the menu scrolls when the window is short: the foot
                (her account, the site, signing out) stays in view
                (StudioNav). */}
            <div className="hidden w-28 shrink-0 border-r border-border bg-sidebar md:block lg:w-64">
                <div className="sticky top-0 flex h-svh flex-col p-2 lg:p-4 studio-short:py-2">
                    {/* In a short window the two lines stand side by
                        side, to leave the menu its room. */}
                    <p className="mb-4 hidden px-3 pt-1 lg:block studio-short:mb-1 studio-short:flex studio-short:flex-wrap studio-short:items-baseline studio-short:gap-x-2">
                        <span className="block text-lg font-semibold">
                            {name}
                        </span>
                        <span className="block text-base text-muted-foreground">
                            Studio
                        </span>
                    </p>
                    <StudioNav layout="responsive" />
                </div>
            </div>

            <div className="flex min-w-0 flex-1 flex-col">
                <header className="sticky top-0 z-30 flex min-h-16 items-center gap-3 border-b border-border bg-background px-4 sm:px-6 lg:hidden">
                    <Sheet open={menuOpen} onOpenChange={setMenuOpen}>
                        <SheetTrigger asChild>
                            <Button variant="outline" className="md:hidden">
                                <Menu aria-hidden="true" className="size-5" />
                                Menu
                            </Button>
                        </SheetTrigger>
                        <SheetContent
                            side="left"
                            // The menu itself takes the focus, so the
                            // next Tab is its first link. Left to itself
                            // the sheet passes over links and lands on
                            // the first button, "Sign out".
                            onOpenAutoFocus={(event) => {
                                event.preventDefault();
                                (event.currentTarget as HTMLElement).focus({
                                    preventScroll: true,
                                });
                            }}
                            className="w-[min(20rem,85vw)] gap-0 overflow-y-auto bg-sidebar p-4 outline-none"
                        >
                            <SheetHeader className="mb-2 p-0 pr-10">
                                <SheetTitle className="text-lg">
                                    {name}: Studio
                                </SheetTitle>
                                <SheetDescription className="sr-only">
                                    The studio menu
                                </SheetDescription>
                            </SheetHeader>
                            <StudioNav layout="full" />
                        </SheetContent>
                    </Sheet>

                    <p className="min-w-0 flex-1 truncate text-lg font-semibold">
                        <span className="max-sm:sr-only">{name} · </span>
                        Studio
                    </p>

                    <p
                        data-test="signed-in-person-bar"
                        className="min-w-0 text-right leading-tight"
                    >
                        <span className="block truncate text-base font-semibold">
                            {auth.user.name}
                        </span>
                        {auth.roleLabel && (
                            <span className="block text-sm text-muted-foreground">
                                {auth.roleLabel}
                            </span>
                        )}
                    </p>
                </header>

                {/* Only on a test site with a list of the addresses it may
                    write to, and only for an owner or administrator
                    (HandleInertiaRequests). */}
                {mailToListedOnly && (
                    <p
                        data-test="mail-to-listed-only"
                        className="border-b border-border bg-muted px-4 py-2 text-sm text-muted-foreground sm:px-6 lg:px-10"
                    >
                        This is a test site. It only sends email to listed
                        addresses.
                    </p>
                )}

                <main
                    id="main"
                    tabIndex={-1}
                    className="mx-auto w-full max-w-5xl flex-1 px-4 pt-6 pb-10 outline-none sm:px-6 lg:px-10 lg:pt-10"
                >
                    <PageErrorBoundary
                        resetKey={page}
                        fallback={<StudioPageProblem />}
                    >
                        {children}
                    </PageErrorBoundary>
                </main>
            </div>
            <StudioProblemNotice />
            {/* The studio's short messages ("Saved", an undo). Here and in
                the other studio and sign-in frames, never on the public
                site, which has none to show (components/ui/sonner.tsx). */}
            <Toaster />
        </div>
    );
}
