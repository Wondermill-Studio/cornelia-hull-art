<?php

namespace Tests\Support\Photos;

use App\Photos\Color\IccProfile;
use Imagick;
use ImagickDraw;
use ImagickPixel;
use RuntimeException;

/**
 * Sample photographs made in code at test time (plan section 13, "Sample
 * photographs"). Never real artwork: the repository is public. Each is
 * written into a temporary folder of its own, removed by cleanUp().
 *
 * Most samples are an "upright" picture with a red block in its top-left
 * corner on a white ground, so a test can tell which way up a result is
 * and whether anything was cut off (a green block sits in the bottom-right
 * corner).
 */
final class SyntheticPhotos
{
    public const PATCH = [200, 80, 60];

    private string $directory;

    private int $made = 0;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir().'/synthetic-photos-'.bin2hex(random_bytes(6));

        if (! mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new RuntimeException('Could not make a folder for the sample photographs.');
        }
    }

    /**
     * ImageMagick's time limit counts from when it was last set, for the
     * whole process. PhotoConverter sets it before each conversion; a
     * sample drawn here long after the last conversion in a test run would
     * otherwise be stopped as over time, which ends the run. Setting the
     * same limit again starts the count afresh and changes nothing else.
     */
    private static function restartImageMagickClock(): void
    {
        if (defined(Imagick::class.'::RESOURCETYPE_TIME')) {
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_TIME, Imagick::getResourceLimit(Imagick::RESOURCETYPE_TIME));
        }
    }

    public function cleanUp(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }

        @rmdir($this->directory);
    }

    /** An upright picture of the given size, as an Imagick image. */
    public function picture(int $width, int $height, string $ground = 'white'): Imagick
    {
        self::restartImageMagickClock();
        $image = new Imagick;
        $image->newImage($width, $height, new ImagickPixel($ground));
        $block = max(1, intdiv(min($width, $height), 4));

        $draw = new ImagickDraw;
        $draw->setFillColor(new ImagickPixel('rgb(255,0,0)'));
        $draw->rectangle(0, 0, $block - 1, $block - 1);
        $draw->setFillColor(new ImagickPixel('rgb(0,160,0)'));
        $draw->rectangle($width - $block, $height - $block, $width - 1, $height - 1);
        $image->drawImage($draw);

        return $image;
    }

    public function jpeg(int $width = 600, int $height = 400, int $quality = 90): string
    {
        return $this->save($this->picture($width, $height), 'jpeg', $quality);
    }

    public function png(int $width = 600, int $height = 400): string
    {
        return $this->save($this->picture($width, $height), 'png');
    }

    public function webp(int $width = 600, int $height = 400): string
    {
        return $this->save($this->picture($width, $height), 'webp', 90);
    }

    /** A PNG whose ground is fully transparent; the blocks are opaque. */
    public function pngWithAlpha(int $width = 600, int $height = 400): string
    {
        return $this->save($this->picture($width, $height, 'transparent'), 'png');
    }

    /**
     * A JPEG stored on its side with EXIF orientation 6 ("turn 90 degrees
     * clockwise to view"), carrying location, camera, serial number,
     * software and author fields, an XMP packet naming an author, and a
     * comment. Upright, it is $width x $height.
     */
    public function jpegWithMetadata(int $width = 600, int $height = 400, int $orientation = 6): string
    {
        $picture = $this->picture($width, $height);

        if ($orientation === 6) {
            // Stored turned 90 degrees anticlockwise; viewing turns it back.
            $picture->rotateImage(new ImagickPixel('white'), -90);
        }

        $picture->setImageFormat('jpeg');
        $picture->setImageCompressionQuality(90);
        $jpeg = $picture->getImageBlob();
        $picture->clear();

        $exif = Exif::block([
            'make' => 'Synthetic Camera Works',
            'model' => 'Model SYN-1',
            'software' => 'Synthetic Editor 9.9',
            'artist' => 'Synthetic Author',
            'copyright' => 'Synthetic Copyright Holder',
            'orientation' => $orientation,
            'serial' => 'SERIAL-0042-SYN',
            'owner' => 'Synthetic Owner',
            'lens' => 'Synthetic Lens 50mm',
            'gps' => [[51, 1], [30, 1], [1234, 100], 'N', [0, 1], [7, 1], [3999, 100], 'W'],
        ]);
        $xmp = "\xFF\xE1".pack('n', 2 + strlen($packet = "http://ns.adobe.com/xap/1.0/\0".self::xmpPacket())).$packet;
        $comment = "\xFF\xFE".pack('n', 2 + strlen($text = 'Synthetic comment by Synthetic Author')).$text;

        return $this->write(substr($jpeg, 0, 2).$exif.$xmp.$comment.substr($jpeg, 2), 'jpg');
    }

    /** A JPEG with an EXIF orientation flag of the given value, even an invalid one. */
    public function jpegWithOrientation(int $orientation, int $width = 600, int $height = 400): string
    {
        $jpeg = (string) file_get_contents($this->jpeg($width, $height));

        return $this->write(substr($jpeg, 0, 2).Exif::block(['orientation' => $orientation]).substr($jpeg, 2), 'jpg');
    }

    /**
     * A flat colour patch, tagged with the given ICC profile, as a JPEG.
     *
     * @param  array{0: int, 1: int, 2: int}  $rgb
     */
    public function jpegWithProfile(string $profile, array $rgb = self::PATCH, int $width = 300, int $height = 200): string
    {
        self::restartImageMagickClock();
        $image = new Imagick;
        $image->newImage($width, $height, new ImagickPixel(sprintf('rgb(%d,%d,%d)', ...$rgb)));
        $image->profileImage('icc', $profile);

        return $this->save($image, 'jpeg', 95);
    }

    public function displayP3Patch(): string
    {
        return $this->jpegWithProfile(IccProfile::displayP3());
    }

    public function wideGamutPatch(): string
    {
        return $this->jpegWithProfile(IccProfile::adobeRgbPrimaries());
    }

    /** A JPEG of about the given megapixels with a 3:2 shape and busy content. */
    public function largeJpeg(float $megapixels, int $quality = 85): string
    {
        $width = (int) round(sqrt($megapixels * 1_000_000 * 1.5));
        $height = (int) round($width / 1.5);
        $image = $this->picture($width, $height, 'rgb(120,140,160)');
        $image->addNoiseImage(Imagick::NOISE_GAUSSIAN);

        return $this->save($image, 'jpeg', $quality);
    }

    /**
     * A small, valid JPEG whose header claims another size. Decoding it in
     * full would fail or waste memory: only the header may be believed.
     */
    public function jpegClaiming(int $width, int $height): string
    {
        $jpeg = (string) file_get_contents($this->jpeg(64, 48));

        for ($offset = 2; $offset < strlen($jpeg) - 9;) {
            if ($jpeg[$offset] !== "\xFF") {
                throw new RuntimeException('Could not find the frame header.');
            }

            $marker = ord($jpeg[$offset + 1]);
            $length = unpack('n', substr($jpeg, $offset + 2, 2))[1];

            if ($marker >= 0xC0 && $marker <= 0xC2) {
                $jpeg = substr_replace($jpeg, pack('nn', $height, $width), $offset + 5, 4);

                return $this->write($jpeg, 'jpg');
            }

            $offset += 2 + $length;
        }

        throw new RuntimeException('Could not find the frame header.');
    }

    /** A PNG whose header claims another size. */
    public function pngClaiming(int $width, int $height): string
    {
        $png = (string) file_get_contents($this->png(64, 48));
        $png = substr_replace($png, pack('NN', $width, $height), 16, 8);
        $png = substr_replace($png, pack('N', crc32(substr($png, 12, 17))), 29, 4);

        return $this->write($png, 'png');
    }

    /** The first part of a valid file, as an interrupted copy leaves it. */
    public function truncated(string $path, float $keep = 0.5): string
    {
        $bytes = (string) file_get_contents($path);

        return $this->write(substr($bytes, 0, (int) (strlen($bytes) * $keep)), pathinfo($path, PATHINFO_EXTENSION));
    }

    /** A file that starts like a JPEG and then is noise. */
    public function corruptJpeg(): string
    {
        return $this->write("\xFF\xD8\xFF\xE0".random_bytes(4000), 'jpg');
    }

    /**
     * A valid JPEG with a PHP script and an HTML page appended after the end
     * of the image.
     */
    public function polyglot(): string
    {
        $jpeg = (string) file_get_contents($this->jpeg(300, 200));

        return $this->write($jpeg.self::POLYGLOT_PAYLOAD, 'jpg');
    }

    public const POLYGLOT_PAYLOAD = "<?php echo 'polyglot-php-ran'; ?><html><body><script>document.title='polyglot-html-ran'</script></body></html>";

    /**
     * Leading bytes of a refused kind, padded to look like a real file.
     */
    public function refusedKind(string $kind): string
    {
        [$head, $extension] = match ($kind) {
            'heic' => [pack('N', 24).'ftypheic'.pack('N', 0).'mif1heic', 'heic'],
            'avif' => [pack('N', 24).'ftypavif'.pack('N', 0).'mif1avif', 'avif'],
            'mp4' => [pack('N', 24).'ftypisom'.pack('N', 512).'isomiso2', 'mp4'],
            'mov' => [pack('N', 20).'ftypqt  '.pack('N', 0).'qt  ', 'mov'],
            'tiff' => ["II*\x00\x08\x00\x00\x00", 'tif'],
            'nef' => ["MM\x00*\x00\x00\x00\x08", 'nef'],
            'cr2' => ["II*\x00\x10\x00\x00\x00CR\x02\x00", 'cr2'],
            'psd' => ["8BPS\x00\x01", 'psd'],
            'pdf' => ["%PDF-1.7\n", 'pdf'],
            'svg' => ['<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>', 'svg'],
            'svg-bare' => ["\n  <svg xmlns=\"http://www.w3.org/2000/svg\"><script>alert(1)</script></svg>", 'jpg'],
            'gif' => ['GIF89a', 'gif'],
            'webm' => ["\x1A\x45\xDF\xA3", 'webm'],
            'text' => ['Just some words, not a photo.', 'jpg'],
            default => throw new RuntimeException("No sample of kind {$kind}."),
        };

        return $this->write($head.str_repeat("\0", 2048), $extension);
    }

    private function save(Imagick $image, string $format, int $quality = 90): string
    {
        $image->setImageFormat($format);
        $image->setImageCompressionQuality($quality);
        $bytes = $image->getImageBlob();
        $image->clear();

        return $this->write($bytes, $format === 'jpeg' ? 'jpg' : $format);
    }

    private function write(string $bytes, string $extension): string
    {
        $path = sprintf('%s/sample-%03d.%s', $this->directory, ++$this->made, $extension);
        file_put_contents($path, $bytes);

        return $path;
    }

    private static function xmpPacket(): string
    {
        return '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?>'
            .'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            .'<rdf:Description xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:tiff="http://ns.adobe.com/tiff/1.0/">'
            .'<dc:creator><rdf:Seq><rdf:li>Synthetic Author</rdf:li></rdf:Seq></dc:creator>'
            .'<tiff:Model>Model SYN-1</tiff:Model>'
            .'</rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
    }
}
