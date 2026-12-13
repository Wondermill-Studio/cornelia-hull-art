<?php

namespace Tests\Unit\Photos;

use App\Photos\Upload\FileSniffer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The kind of a file is decided by its leading bytes, never by its name.
 */
class FileSnifferTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string|null}>
     */
    public static function files(): array
    {
        $ftyp = fn (string $major, string $compatible): string => pack('N', 24).'ftyp'.$major.pack('N', 0).$compatible;

        return [
            'JPEG' => ["\xFF\xD8\xFF\xE0\x00\x10JFIF", 'photo.png', 'jpeg'],
            'PNG' => ["\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDR", 'photo.jpg', 'png'],
            'WebP' => ['RIFF'.pack('V', 100).'WEBPVP8 ', 'photo.jpg', 'webp'],
            'HEIC' => [$ftyp('heic', 'mif1heic'), 'photo.jpg', null],
            'HEIF by compatible brand' => [$ftyp('mif1', 'mif1heix'), 'photo.jpg', null],
            'AVIF' => [$ftyp('avif', 'mif1avif'), 'photo.jpg', null],
            'MP4' => [$ftyp('isom', 'isomiso2'), 'photo.jpg', null],
            'Canon CR3' => [$ftyp('crx ', 'crx isom'), 'photo.jpg', null],
            'TIFF' => ["II*\x00\x08\x00\x00\x00", 'photo.jpg', null],
            'Nikon NEF (TIFF inside)' => ["MM\x00*\x00\x00\x00\x08", 'DSC_0001.NEF', null],
            'Canon CR2' => ["II*\x00\x10\x00\x00\x00CR\x02\x00", 'IMG.jpg', null],
            'Fujifilm RAF' => ['FUJIFILMCCD-RAW 0201', 'x.jpg', null],
            'PSD' => ['8BPS'."\x00\x01", 'photo.jpg', null],
            'PDF' => ["%PDF-1.7\n", 'photo.jpg', null],
            'SVG' => ['<?xml version="1.0"?><svg/>', 'photo.jpg', null],
            'SVG without a declaration' => ["  <svg xmlns='http://www.w3.org/2000/svg'/>", 'photo.jpg', null],
            'GIF' => ['GIF89a', 'photo.jpg', null],
            'WebM' => ["\x1A\x45\xDF\xA3", 'photo.jpg', null],
            'AVI' => ['RIFF'.pack('V', 100).'AVI LIST', 'photo.jpg', null],
            'text named .jpg' => ['Hello, not a photo', 'photo.jpg', null],
            'empty' => ['', 'photo.jpg', null],
        ];
    }

    #[DataProvider('files')]
    public function test_the_kind_comes_from_the_leading_bytes(string $head, string $name, ?string $kind): void
    {
        $result = FileSniffer::sniff($head, $name);

        $this->assertSame($kind, $result->kind);
        $this->assertSame($kind !== null, $result->isAccepted());
    }

    public function test_each_refused_kind_gets_its_own_advice(): void
    {
        $ftyp = fn (string $major, string $compatible): string => pack('N', 24).'ftyp'.$major.pack('N', 0).$compatible;

        $this->assertSame('heic', FileSniffer::sniff($ftyp('heic', 'mif1heic'))->refusal);
        $this->assertSame('avif', FileSniffer::sniff($ftyp('avif', 'mif1avif'))->refusal);
        $this->assertSame('video', FileSniffer::sniff($ftyp('isom', 'isomiso2'))->refusal);
        $this->assertSame('video', FileSniffer::sniff($ftyp('qt  ', 'qt  '))->refusal);
        $this->assertSame('raw', FileSniffer::sniff($ftyp('crx ', 'crx isom'))->refusal);
        $this->assertSame('tiff', FileSniffer::sniff("II*\x00\x08\x00\x00\x00", 'scan.tif')->refusal);
        $this->assertSame('raw', FileSniffer::sniff("II*\x00\x08\x00\x00\x00", 'DSC_0001.ARW')->refusal);
        $this->assertSame('raw', FileSniffer::sniff("II*\x00\x08\x00\x00\x00", 'IMG_1.dng')->refusal);
        $this->assertSame('psd', FileSniffer::sniff('8BPS')->refusal);
        $this->assertSame('pdf', FileSniffer::sniff('%PDF-1.4')->refusal);
        $this->assertSame('svg', FileSniffer::sniff('<svg>')->refusal);
        $this->assertSame('gif', FileSniffer::sniff('GIF87a')->refusal);
        $this->assertSame('unknown', FileSniffer::sniff('MZ')->refusal);
        $this->assertSame('empty', FileSniffer::sniff('')->refusal);
    }

    public function test_a_name_never_makes_a_file_acceptable(): void
    {
        foreach (['photo.jpg', 'photo.jpeg', 'photo.png', 'photo.webp'] as $name) {
            $this->assertFalse(FileSniffer::sniff('<html><body>hi</body></html>', $name)->isAccepted());
            $this->assertFalse(FileSniffer::sniff("<?php echo 'x';", $name)->isAccepted());
        }
    }
}
