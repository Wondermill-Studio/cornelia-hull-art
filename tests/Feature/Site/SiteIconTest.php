<?php

declare(strict_types=1);

namespace Tests\Feature\Site;

use App\Support\ReservedPaths;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The site's icon: files in public/, named in every page's head and in
 * the manifest (docs/development.md, "The site's icon").
 */
final class SiteIconTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array{int, int}> */
    private const PICTURES = [
        'favicon-16x16.png' => [16, 16],
        'favicon-32x32.png' => [32, 32],
        'apple-touch-icon.png' => [180, 180],
        'android-chrome-192x192.png' => [192, 192],
        'android-chrome-512x512.png' => [512, 512],
    ];

    public function test_every_icon_file_is_there_at_its_size_and_no_page_can_take_its_address(): void
    {
        foreach (self::PICTURES as $file => [$width, $height]) {
            $size = getimagesize(public_path($file));

            $this->assertIsArray($size, "{$file} is not a picture.");
            $this->assertSame([$width, $height, IMAGETYPE_PNG], [$size[0], $size[1], $size[2]], $file);
            $this->assertContains($file, ReservedPaths::LIST);
        }

        $this->assertSame("\x00\x00\x01\x00", substr((string) file_get_contents(public_path('favicon.ico')), 0, 4));
        $this->assertContains('favicon.ico', ReservedPaths::LIST);
        $this->assertContains('site.webmanifest', ReservedPaths::LIST);
        $this->assertFileDoesNotExist(public_path('favicon.svg'), 'The starter kit\'s icon is gone.');
    }

    public function test_the_apple_icon_has_no_transparency(): void
    {
        // iOS paints transparent parts black. Colour type 2 is plain RGB:
        // no alpha channel at all.
        $header = (string) file_get_contents(public_path('apple-touch-icon.png'), false, null, 0, 26);

        $this->assertSame(2, ord($header[25]));
    }

    public function test_the_manifest_names_the_site_and_icons_that_exist_and_are_not_cut_to_a_shape(): void
    {
        $manifest = json_decode((string) file_get_contents(public_path('site.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('Cornelia Hull', $manifest['name']);
        $this->assertSame('browser', $manifest['display']);
        $this->assertCount(2, $manifest['icons']);

        foreach ($manifest['icons'] as $icon) {
            $file = ltrim($icon['src'], '/');

            $this->assertArrayHasKey($file, self::PICTURES);
            $this->assertSame(implode('x', self::PICTURES[$file]), $icon['sizes']);
            $this->assertSame('any', $icon['purpose']);
        }
    }

    public function test_public_and_studio_pages_name_the_icon_in_their_head(): void
    {
        foreach (['/', '/login'] as $address) {
            $this->get($address)->assertOk()
                ->assertSee('<link rel="icon" href="/favicon.ico" sizes="48x48">', false)
                ->assertSee('<link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">', false)
                ->assertSee('<link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png">', false)
                ->assertSee('<link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">', false)
                ->assertSee('<link rel="manifest" href="/site.webmanifest">', false)
                ->assertDontSee('favicon.svg', false);
        }
    }
}
