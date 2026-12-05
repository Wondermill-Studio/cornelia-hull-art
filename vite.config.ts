import { execFileSync } from 'node:child_process';
import { readdirSync } from 'node:fs';
import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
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
        ],
        sortTailwindcss: {
            functions: ['clsx', 'cn', 'cva'],
            stylesheet: 'resources/css/app.css',
        },
    },
});
