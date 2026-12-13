<?php

namespace Tests\Feature;

use App\Support\Themes;
use Tests\TestCase;

/**
 * The fonts in the production build (`npm run build`, which CI and
 * `make ci` run before the tests): one @font-face rule per face, WOFF2 only,
 * and exactly the faces the themes ask for.
 *
 * The font plugin wrote each face twice, a WOFF2 rule and then a WOFF rule
 * with the same descriptors. The later rule wins, so every page preloaded
 * the WOFF2 and then downloaded and drew with the WOFF as well.
 * vite.config.ts (woff2Only) keeps the WOFF2 rule alone.
 */
class BuiltFontsTest extends TestCase
{
    /**
     * @return array{style: array{file: string, familyStyles: array<string, string>}, preloads: list<array{alias: string, file: string, type: string}>, families: array<string, array{family: string, variants: array<string, array{files: list<array{file: string, format: string}>}>}>}
     */
    private function manifest(): array
    {
        $path = public_path('build/fonts-manifest.json');

        $this->assertFileExists($path, 'Build the assets first: npm run build (make ci does).');

        /** @var array{style: array{file: string, familyStyles: array<string, string>}, preloads: list<array{alias: string, file: string, type: string}>, families: array<string, array{family: string, variants: array<string, array{files: list<array{file: string, format: string}>}>}>} */
        return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Every @font-face rule in a stylesheet: its descriptors (family, style,
     * weight, unicode-range) and the addresses in its src.
     *
     * @return list<array{face: string, urls: list<string>}>
     */
    private function faces(string $css): array
    {
        preg_match_all('/@font-face\s*\{([^}]*)\}/', $css, $rules);

        $faces = [];

        foreach ($rules[1] as $body) {
            $descriptor = fn (string $name): string => preg_match('/(?:^|;)\s*'.$name.':\s*([^;]+);/', $body, $m) ? trim($m[1]) : '';

            preg_match_all('/url\("?([^")]+)"?\)/', $descriptor('src'), $urls);

            $faces[] = [
                'face' => implode('|', [$descriptor('font-family'), $descriptor('font-style'), $descriptor('font-weight'), $descriptor('unicode-range')]),
                'urls' => $urls[1],
            ];
        }

        return $faces;
    }

    /**
     * @param  list<array{face: string, urls: list<string>}>  $faces
     */
    private function assertOneWoff2RulePerFace(array $faces, string $where): void
    {
        $this->assertNotSame([], $faces, "{$where} declares no fonts");

        $names = array_column($faces, 'face');
        $this->assertSame(
            [],
            array_values(array_unique(array_diff_assoc($names, array_unique($names)))),
            "{$where} declares a face more than once",
        );

        foreach ($faces as $face) {
            // The metric-matched fallback faces use local() and no url().
            foreach ($face['urls'] as $url) {
                $this->assertStringEndsWith('.woff2', $url, "{$where}: {$face['face']} is not WOFF2");
                $this->assertFileExists(public_path(ltrim((string) parse_url($url, PHP_URL_PATH), '/')));
            }
        }
    }

    public function test_the_font_stylesheet_has_one_woff2_rule_per_face(): void
    {
        $manifest = $this->manifest();

        $this->assertOneWoff2RulePerFace(
            $this->faces((string) file_get_contents(public_path('build/'.$manifest['style']['file']))),
            $manifest['style']['file'],
        );
    }

    public function test_each_familys_inline_styles_have_one_woff2_rule_per_face(): void
    {
        // What the @fonts directive puts in each page's <head>.
        foreach ($this->manifest()['style']['familyStyles'] as $alias => $css) {
            $this->assertOneWoff2RulePerFace($this->faces($css), "the {$alias} styles");
        }
    }

    public function test_the_manifest_lists_woff2_files_only_and_preloads_what_the_styles_use(): void
    {
        $manifest = $this->manifest();

        foreach ($manifest['families'] as $alias => $family) {
            foreach ($family['variants'] as $variant => $entry) {
                $this->assertNotSame([], $entry['files']);

                foreach ($entry['files'] as $file) {
                    $this->assertSame('woff2', $file['format'], "{$alias} {$variant}");
                    $this->assertStringEndsWith('.woff2', $file['file']);
                }
            }
        }

        foreach ($manifest['preloads'] as $preload) {
            $this->assertSame('font/woff2', $preload['type']);
            $this->assertStringContainsString(
                '/build/'.$preload['file'].'"',
                $manifest['style']['familyStyles'][$preload['alias']],
                "{$preload['file']} is preloaded but no @font-face rule uses it",
            );
        }

        $this->assertSame(
            [],
            glob(public_path('build/assets/*.woff')) ?: [],
            'The build still writes WOFF files nobody asks for',
        );
    }

    public function test_the_build_has_exactly_the_faces_the_themes_ask_for(): void
    {
        $expected = ['instrument-sans' => ['400:normal', '500:normal', '600:normal']];

        foreach (app(Themes::class)->all() as $theme) {
            foreach ($theme->fontDefinitions() as $definition) {
                $variants = $expected[$definition['alias']] ?? [];

                foreach ($definition['weights'] as $weight) {
                    foreach ($definition['styles'] as $style) {
                        $variants[] = "{$weight}:{$style}";
                    }
                }

                $expected[$definition['alias']] = array_values(array_unique($variants));
            }
        }

        $actual = array_map(fn (array $family): array => array_keys($family['variants']), $this->manifest()['families']);

        ksort($expected);
        ksort($actual);
        $expected = array_map(fn (array $variants): array => collect($variants)->sort()->values()->all(), $expected);
        $actual = array_map(fn (array $variants): array => collect($variants)->sort()->values()->all(), $actual);

        $this->assertSame($expected, $actual);
    }
}
