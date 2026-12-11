import { useFlashToast } from '@/hooks/use-flash-toast';
import { useAppearance } from '@/hooks/use-appearance';
import { Toaster as Sonner, type ToasterProps } from 'sonner';

function Toaster({ ...props }: ToasterProps) {
    const { appearance } = useAppearance();

    useFlashToast();

    return (
        <Sonner
            theme={appearance}
            className="toaster group"
            // Centred at the foot of the window. Where a screen keeps its
            // ActionBar there, the message is lifted clear of it, so it
            // never covers the Save button; elsewhere it sits low, away
            // from the buttons just pressed (--toast-lift, app.css).
            position="bottom-center"
            offset={{ bottom: 'var(--toast-lift, 6.5rem)' }}
            mobileOffset={{ bottom: 'var(--toast-lift, 6.5rem)' }}
            // Long enough to be read, in the page's own text size.
            duration={8000}
            toastOptions={{ style: { fontSize: '1rem', lineHeight: 1.5 } }}
            style={
                {
                    '--normal-bg': 'var(--popover)',
                    '--normal-text': 'var(--popover-foreground)',
                    '--normal-border': 'var(--border)',
                    // Room for a sentence on one or two lines (the undo
                    // message takes this width too).
                    '--width': 'min(32rem, calc(100vw - 2rem))',
                    // The page's own typeface, not the library's.
                    fontFamily: 'inherit',
                    // Under an open dialog and its veil, never on top of
                    // its buttons (dialogs are z-50): a message waits,
                    // dimmed, until the question is answered.
                    zIndex: 40,
                } as React.CSSProperties
            }
            {...props}
        />
    );
}

export { Toaster };
