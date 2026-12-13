import { execFileSync } from 'node:child_process';
import { readdirSync } from 'node:fs';
import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import type { Plugin } from 'vite-plus';
import { defineConfig, lazyPlugins } from 'vite-plus';

type ThemeFont = {
    family: string;
    alias: string;
    weights: number[];
    styles: ('normal' | 'italic')[];
    preload: boolean;
};

// Every theme stylesheet is its own entry, so a page loads only its theme.
const themeStylesheets = (): string[] =>
    readdirSync('resources/css/themes')
        .filter((file) => file.endsWith('.css'))
        .map((file) => `resources/css/themes/${file}`);

// Theme fonts are listed once, in the theme registry (config/site.php).
const themeFonts = () =>
    (
        JSON.parse(
            execFileSync('php', ['artisan', 'theme:fonts'], {
                encoding: 'utf8',
            }),
        ) as ThemeFont[]
    ).map((font) =>
        bunny(font.family, {
            alias: font.alias,
            weights: font.weights,
            styles: font.styles,
            preload: font.preload
                ? font.weights.map((weight) => ({ weight }))
                : false,
        }),
    );

/**
 * One @font-face rule per face, WOFF2 only.
 *
 * Bunny answers each face with a WOFF2 and a WOFF source. The font plugin
 * (laravel-vite-plugin 3.2) writes each source of a face that has a
 * unicode-range as a rule of its own, WOFF2 first, with the same
 * descriptors; the later rule wins, so every page preloaded the WOFF2 and
 * then downloaded and drew with the WOFF too. Every browser the site
 * supports reads WOFF2, so the WOFF rules, their entries in
 * fonts-manifest.json and their files are dropped from the build.
 * tests/Feature/BuiltFontsTest.php and tests/Browser/fonts.spec.ts check
 * the result.
 *
 * Applies to the production build only; the Vite dev server serves the
 * plugin's fonts as they are.
 */
const woff2Only = (): Plugin => {
    const fontFace = /@font-face\s*\{[^}]*\}/g;
    const descriptors = (rule: string) =>
        rule
            .split('\n')
            .filter((line) => !line.trim().startsWith('src:'))
            .join('\n');
    const urls = (rule: string) =>
        Array.from(rule.matchAll(/url\("([^"]+)"\)/g), (match) => match[1]);

    // Drops each rule with no WOFF2 source whose face has a WOFF2 rule.
    const prune = (css: string, dropped: Set<string>) => {
        const withWoff2 = new Set(
            Array.from(css.matchAll(fontFace), ([rule]) => rule)
                .filter((rule) => rule.includes('format("woff2")'))
                .map(descriptors),
        );

        return css.replace(
            new RegExp(`(?:\\n\\n)?${fontFace.source}`, 'g'),
            (rule) => {
                if (
                    rule.includes('format("woff2")') ||
                    !withWoff2.has(descriptors(rule.replace(/^\n\n/, '')))
                ) {
                    return rule;
                }

                urls(rule).forEach((url) => dropped.add(url));

                return '';
            },
        );
    };

    return {
        name: 'woff2-only-fonts',
        apply: 'build',
        enforce: 'post',
        generateBundle(_options, bundle) {
            const manifestAsset = bundle['fonts-manifest.json'];

            if (manifestAsset?.type !== 'asset') {
                return;
            }

            const manifest = JSON.parse(String(manifestAsset.source)) as {
                style: { file?: string; familyStyles: Record<string, string> };
                families: Record<
                    string,
                    {
                        variants: Record<
                            string,
                            { files: { file?: string; format: string }[] }
                        >;
                    }
                >;
            };
            const dropped = new Set<string>();

            for (const alias of Object.keys(manifest.style.familyStyles)) {
                manifest.style.familyStyles[alias] = prune(
                    manifest.style.familyStyles[alias],
                    dropped,
                );
            }

            const stylesheet = manifest.style.file
                ? bundle[manifest.style.file]
                : undefined;

            if (stylesheet?.type === 'asset') {
                stylesheet.source = prune(String(stylesheet.source), dropped);
            }

            // The same files, as paths inside the build directory.
            const droppedFiles = new Set(
                Object.keys(bundle).filter((fileName) =>
                    Array.from(dropped).some((url) =>
                        url.endsWith(`/${fileName}`),
                    ),
                ),
            );

            for (const family of Object.values(manifest.families)) {
                for (const variant of Object.values(family.variants)) {
                    variant.files = variant.files.filter(
                        (file) => !droppedFiles.has(file.file ?? ''),
                    );
                }
            }

            for (const fileName of droppedFiles) {
                delete bundle[fileName];
            }

            manifestAsset.source = JSON.stringify(manifest, null, 2);
        },
    };
};

export default defineConfig({
    plugins: lazyPlugins(() => [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.tsx',
                ...themeStylesheets(),
            ],
            refresh: true,
            fonts: [
                // The studio's font.
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
                ...themeFonts(),
            ],
        }),
        // After the font plugin, which is also a post plugin.
        woff2Only(),
        inertia(),
        react({ compiler: true }),
        tailwindcss(),
        wayfinder({
            formVariants: true,
        }),
    ]),
    // In the Podman dev stack (compose.yaml sets VITE_CONTAINER=1) Vite must
    // listen on all interfaces, while the browser on the host still connects
    // to localhost for assets and HMR.
    server: {
        ...(process.env.VITE_CONTAINER
            ? {
                  host: '0.0.0.0',
                  port: Number(process.env.VITE_PORT ?? 5173),
                  strictPort: true,
                  hmr: {
                      host: process.env.VITE_HMR_HOST ?? 'localhost',
                      clientPort: Number(process.env.VITE_PORT ?? 5173),
                  },
                  cors: true,
              }
            : {}),
        watch: {
            usePolling: Boolean(process.env.VITE_USE_POLLING),
            ignored: [
                '**/.agents/**',
                '**/.claude/**',
                '**/.cursor/**',
                '**/.junie/**',
                // Logs, caches and browser-test output (HTML trace files
                // there would otherwise reload pages in the middle of a test).
                '**/storage/**',
                '**/vendor/**',
            ],
        },
    },
    lint: {
        ignorePatterns: [
            'vendor/**',
            'node_modules/**',
            'public/**',
            'bootstrap/ssr/**',
            'tailwind.config.js',
            'resources/js/actions/**',
            'resources/js/components/ui/*',
            'resources/js/routes/**',
            'resources/js/wayfinder/**',
        ],
        options: {
            denyWarnings: true,
            typeAware: true,
        },
        overrides: [
            {
                // A public page goes on rendering while it is being left,
                // and `usePage()` then describes the page that took its
                // place (docs/motion.md, "A page that is being left").
                files: [
                    'resources/js/pages/site/**',
                    'resources/js/components/site/**',
                    'resources/js/components/exhibition/**',
                ],
                rules: {
                    'no-restricted-imports': [
                        'error',
                        {
                            paths: [
                                {
                                    name: '@inertiajs/react',
                                    importNames: ['usePage'],
                                    message:
                                        "Use useOwnPage() from '@/motion': while a page is being left, usePage() already describes the page that replaced it (docs/motion.md).",
                                },
                            ],
                        },
                    ],
                },
            },
        ],
    },
    fmt: {
        printWidth: 80,
        tabWidth: 4,
        singleQuote: true,
        semi: true,
        singleAttributePerLine: false,
        htmlWhitespaceSensitivity: 'css',
        ignorePatterns: [
            '.github/**',
            'composer.json',
            'resources/js/components/ui/*',
            'resources/views/mail/*',
            // The shared Atelier Catalog examples: kept byte for byte.
            'tests/Fixtures/atelier-examples/**',
            // The site's words, as the studio's editor stores them (D-293).
            'database/seeders/site-content/pages/**',
        ],
        sortTailwindcss: {
            functions: ['clsx', 'cn', 'cva'],
            stylesheet: 'resources/css/app.css',
        },
    },
});
