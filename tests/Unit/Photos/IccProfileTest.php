<?php

namespace Tests\Unit\Photos;

use App\Photos\Color\IccProfile;
use App\Photos\Conversion\ImageLibrary;
use Imagick;
use ImagickPixel;
use PHPUnit\Framework\TestCase;

/**
 * The studio's own sRGB profile (and the wide-gamut samples the tests use)
 * are built from published colorimetry. Checked against the known sRGB
 * colorants, by a round trip through the colour engine, and, where the
 * system has them, against independently made profiles.
 */
class IccProfileTest extends TestCase
{
    public function test_the_srgb_colorants_are_the_known_d50_values(): void
    {
        $known = [[0.4361, 0.2225, 0.0139], [0.3851, 0.7169, 0.0971], [0.1431, 0.0606, 0.7141]];
        $built = IccProfile::colorantsD50([[0.64, 0.33], [0.30, 0.60], [0.15, 0.06]]);

        foreach ($known as $i => $xyz) {
            foreach ($xyz as $j => $value) {
                $this->assertEqualsWithDelta($value, $built[$i][$j], 0.0005);
            }
        }
    }

    public function test_the_profile_is_well_formed(): void
    {
        $profile = IccProfile::srgb();

        $this->assertSame(strlen($profile), unpack('N', substr($profile, 0, 4))[1]);
        $this->assertSame('acsp', substr($profile, 36, 4));
        $this->assertSame('mntr', substr($profile, 12, 4));
        $this->assertSame('RGB XYZ ', substr($profile, 16, 8));
    }

    public function test_the_colour_engine_reads_it_and_srgb_to_srgb_changes_nothing(): void
    {
        $image = $this->patch([200, 80, 60]);
        $image->profileImage('icc', IccProfile::srgb());
        $image->profileImage('icc', IccProfile::srgb());

        $this->assertColour([200, 80, 60], $image, 1);
    }

    public function test_display_p3_converts_as_an_independent_profile_does(): void
    {
        $reference = '/usr/share/color/icc/ghostscript/srgb.icc';

        if (! is_readable($reference)) {
            $this->markTestSkipped('No independent sRGB profile on this system to compare with.');
        }

        foreach ([[200, 80, 60], [40, 180, 90], [90, 60, 220], [128, 128, 128]] as $rgb) {
            $ours = $this->patch($rgb);
            $ours->profileImage('icc', IccProfile::displayP3());
            $ours->profileImage('icc', IccProfile::srgb());

            $theirs = $this->patch($rgb);
            $theirs->profileImage('icc', IccProfile::displayP3());
            $theirs->profileImage('icc', (string) file_get_contents($reference));

            $this->assertColour($this->colour($theirs), $ours, 1);
        }
    }

    public function test_the_wide_gamut_sample_converts_as_an_independent_adobe_rgb_profile_does(): void
    {
        $reference = '/usr/share/color/icc/ghostscript/a98.icc';

        if (! is_readable($reference)) {
            $this->markTestSkipped('No independent Adobe RGB (1998) profile on this system to compare with.');
        }

        foreach ([[200, 80, 60], [40, 180, 90], [90, 60, 220]] as $rgb) {
            $ours = $this->patch($rgb);
            $ours->profileImage('icc', IccProfile::adobeRgbPrimaries());
            $ours->profileImage('icc', IccProfile::srgb());

            $theirs = $this->patch($rgb);
            $theirs->profileImage('icc', (string) file_get_contents($reference));
            $theirs->profileImage('icc', IccProfile::srgb());

            $this->assertColour($this->colour($theirs), $ours, 1);
        }
    }

    /**
     * @param  array{0: int, 1: int, 2: int}  $rgb
     */
    private function patch(array $rgb): Imagick
    {
        $image = ImageLibrary::open();
        $image->newImage(4, 4, new ImagickPixel(sprintf('rgb(%d,%d,%d)', ...$rgb)));
        $image->setImageFormat('png');

        return $image;
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function colour(Imagick $image): array
    {
        $c = $image->getImagePixelColor(1, 1)->getColor();

        return [(int) $c['r'], (int) $c['g'], (int) $c['b']];
    }

    /**
     * @param  array{0: int, 1: int, 2: int}  $expected
     */
    private function assertColour(array $expected, Imagick $image, int $delta): void
    {
        foreach ($this->colour($image) as $i => $value) {
            $this->assertEqualsWithDelta($expected[$i], $value, $delta, 'Colour was '.json_encode($this->colour($image)).', expected '.json_encode($expected));
        }
    }
}
