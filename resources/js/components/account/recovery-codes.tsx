import { Check, Copy, Printer } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { useClipboard } from '@/hooks/use-clipboard';

/**
 * Opens the codes alone in a new window and asks the browser to print it,
 * so nothing else on the screen is printed with them.
 */
function printCodes(codes: string[]): void {
    const page = window.open('', '_blank', 'width=480,height=640');

    if (!page) {
        return;
    }

    const doc = page.document;
    doc.title = 'Recovery codes for the studio';

    const heading = doc.createElement('h1');
    heading.textContent = 'Recovery codes for the studio';
    const note = doc.createElement('p');
    note.textContent =
        'If you cannot use your phone, each of these codes lets you sign in to the studio once, instead of the code from your app. Keep this page with your important papers.';
    const list = doc.createElement('ul');

    for (const code of codes) {
        const item = doc.createElement('li');
        item.textContent = code;
        list.appendChild(item);
    }

    doc.body.append(heading, note, list);
    page.focus();
    page.print();
    page.close();
}

/**
 * Recovery codes, shown once (the server will not show them again), with a
 * plain instruction to keep them.
 */
export function RecoveryCodes({ codes }: { codes: string[] }) {
    const [copied, copy] = useClipboard();
    const all = codes.join('\n');

    return (
        <div className="space-y-4">
            <ul
                aria-label="Recovery codes"
                data-test="recovery-codes"
                className="grid grid-cols-1 gap-x-8 gap-y-2 rounded-xl border border-border bg-muted px-5 py-4 font-mono text-lg sm:grid-cols-2"
            >
                {codes.map((code) => (
                    <li key={code} className="select-all">
                        {code}
                    </li>
                ))}
            </ul>

            <div className="flex flex-wrap gap-3">
                <Button
                    type="button"
                    variant="outline"
                    size="lg"
                    onClick={() => printCodes(codes)}
                >
                    <Printer aria-hidden="true" />
                    Print them
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    size="lg"
                    onClick={() => void copy(all)}
                >
                    {copied === all ? (
                        <Check aria-hidden="true" />
                    ) : (
                        <Copy aria-hidden="true" />
                    )}
                    {copied === all ? 'Copied' : 'Copy them'}
                </Button>
            </div>
        </div>
    );
}
