import { AxeBuilder } from '@axe-core/playwright';
import type { Page } from '@playwright/test';

/**
 * The automated accessibility check: axe-core, by Deque, a development
 * dependency only. It finds what a program can find (missing names, wrong
 * roles and ARIA, contrast, landmarks), which is a part of WCAG and not the
 * whole. It supplements the keyboard and screen-reader review by a person
 * and does not replace it (docs/browser-testing.md).
 *
 * Checked against WCAG 2.2 levels A and AA, the project's target: axe's
 * rules for 2.0 and 2.1, which 2.2 keeps, and its one rule for 2.2 itself
 * (the size of a target, 2.5.8).
 */
const tags = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

/**
 * Why the check does not run in Firefox (`make e2e-browsers`). Seen on
 * 7 December 2026 with axe-core 4.14 and Playwright 1.65's Firefox: after
 * axe has run, the page crashes at the next click on the editors of a
 * piece and of a page (8 times of 8), and now and then on Contact (3 of 3
 * in one run, 0 of 6 in the next), in axe's ordinary and its legacy mode
 * alike. No page crashed in any test without axe. The cause is not known.
 * axe reads the document and computes names and roles itself, so
 * Chromium's run, and WebKit's, stand for Firefox here.
 */
export const firefoxCrashes =
    "axe and Playwright's Firefox crash the page; cause not known (a11y-support.ts)";

/**
 * A finding that is known and recorded, and left as it is because its
 * repair would change how the site looks, which waits for the design
 * refinement. Only this rule on these elements is let through: the same
 * rule anywhere else still fails the test, and so does any other rule on
 * these elements. `record` says where the finding is written down.
 */
export type KnownFinding = {
    rule: string;
    /** CSS selectors; an element inside a match counts as matched. */
    selectors: string[];
    record: string;
};

/**
 * Runs axe on the page as it is now. Returns one line per failing element
 * that is not a known finding, which is what a failing test prints.
 */
export async function accessibilityFindings(
    page: Page,
    { known = [] }: { known?: KnownFinding[] } = {},
): Promise<string[]> {
    const results = await new AxeBuilder({ page }).withTags(tags).analyze();
    const found = results.violations.flatMap((violation) =>
        violation.nodes.map((node) => ({
            rule: violation.id,
            impact: violation.impact ?? 'unknown',
            // The element itself: the last selector, when it lies in a frame.
            target: String(node.target[node.target.length - 1]),
            summary: (node.failureSummary ?? '').replace(/\s+/g, ' ').trim(),
        })),
    );

    if (found.length === 0) {
        return [];
    }

    const isKnown = await page.evaluate(
        ({ found, known }) =>
            found.map(({ rule, target }) => {
                let element: Element | null = null;

                try {
                    element = document.querySelector(target);
                } catch {
                    // A selector axe wrote that this document cannot read.
                }

                return known.some(
                    (finding) =>
                        finding.rule === rule &&
                        finding.selectors.some(
                            (selector) => element?.closest(selector) != null,
                        ),
                );
            }),
        { found, known },
    );

    return found
        .filter((_, index) => !isKnown[index])
        .map(
            ({ rule, impact, target, summary }) =>
                `${rule} (${impact}) at ${target}: ${summary}`,
        );
}
