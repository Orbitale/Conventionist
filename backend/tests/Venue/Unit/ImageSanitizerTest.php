<?php

declare(strict_types=1);

namespace App\Tests\Venue\Unit;

use App\Domain\File\ImageRejected;
use App\Domain\File\ImageSanitizer;
use App\Tests\Security\Tooling\UploadFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SEC-10 : type décidé par le contenu, taille et dimensions bornées avant décodage, image
 * réencodée (métadonnées retirées), jamais plus de 4000 px de côté.
 */
final class ImageSanitizerTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        $this->paths = [];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function formats(): iterable
    {
        yield 'PNG' => ['png', 'image/png'];
        yield 'JPEG' => ['jpeg', 'image/jpeg'];
        yield 'WebP' => ['webp', 'image/webp'];
    }

    #[DataProvider('formats')]
    public function testAcceptedFormatsAreReencoded(string $format, string $mimeType): void
    {
        $image = new ImageSanitizer()->sanitize($this->file(UploadFixtures::image($format, '40x30')));

        self::assertSame($mimeType, $image->mimeType);
        self::assertSame([40, 30], [$image->width, $image->height]);
        $info = getimagesizefromstring($image->bytes);
        self::assertIsArray($info);
        self::assertSame([40, 30, $mimeType], [$info[0], $info[1], $info['mime']]);
    }

    public function testMetadataIsStripped(): void
    {
        // Commentaire JPEG (segment COM) inséré après le marqueur de début d'image.
        $jpeg = UploadFixtures::image('jpeg', '20x20');
        $comment = 'secret-gps-48.8566,2.3522';
        $withComment = substr($jpeg, 0, 2)."\xFF\xFE".pack('n', \strlen($comment) + 2).$comment.substr($jpeg, 2);
        self::assertStringContainsString($comment, $withComment);

        $image = new ImageSanitizer()->sanitize($this->file($withComment));

        self::assertSame('image/jpeg', $image->mimeType);
        self::assertStringNotContainsString($comment, $image->bytes);
    }

    /**
     * Polyglotte : image valide suivie d'une archive ou de PHP. Rien de ce qui suit l'image ne reste.
     */
    #[DataProvider('formats')]
    public function testPayloadAppendedToAValidImageDisappears(string $format, string $mimeType): void
    {
        $payload = "<?php system('id'); ?>PK\x03\x04<script>alert(1)</script>";

        $image = new ImageSanitizer()->sanitize($this->file(UploadFixtures::image($format, '40x30').$payload));

        self::assertSame($mimeType, $image->mimeType);
        self::assertStringNotContainsString('<?php', $image->bytes);
        self::assertStringNotContainsString('<script', $image->bytes);
    }

    public function testPayloadInAPngTextChunkDisappears(): void
    {
        $png = UploadFixtures::image('png', '20x20');
        $data = "Comment\0<?php system('id'); ?>";
        $chunk = pack('N', \strlen($data)).'tEXt'.$data.pack('N', crc32('tEXt'.$data));
        // Après l'en-tête (8 octets de signature, 25 de IHDR).
        $image = new ImageSanitizer()->sanitize($this->file(substr($png, 0, 33).$chunk.substr($png, 33)));

        self::assertStringNotContainsString('<?php', $image->bytes);
    }

    /**
     * Bombe de décompression : quelques centaines d'octets qui annoncent 50 000 × 50 000 px. Refusée
     * sur l'en-tête, sans allouer l'image.
     */
    public function testDecompressionBombIsRefusedWithoutDecoding(): void
    {
        $header = pack('NNCCCCC', 50000, 50000, 8, 2, 0, 0, 0);
        $bomb = "\x89PNG\r\n\x1A\n".pack('N', 13).'IHDR'.$header.pack('N', crc32('IHDR'.$header)).pack('N', 0).'IEND'.pack('N', crc32('IEND'));
        $before = memory_get_usage();
        memory_reset_peak_usage();

        try {
            new ImageSanitizer()->sanitize($this->file($bomb));
            self::fail('La bombe aurait dû être refusée.');
        } catch (ImageRejected $rejected) {
            self::assertSame(ImageRejected::DIMENSIONS_TOO_LARGE, $rejected->violationCode);
        }
        self::assertLessThan(4 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testExifOrientationIsAppliedThenRemoved(): void
    {
        // Segment EXIF minimal : orientation 6 (à tourner d'un quart de tour).
        $tiff = "II*\0".pack('V', 8).pack('v', 1).pack('vvVvv', 0x0112, 3, 1, 6, 0).pack('V', 0);
        $exif = "Exif\0\0".$tiff;
        $jpeg = UploadFixtures::image('jpeg', '40x20');
        $image = new ImageSanitizer()->sanitize($this->file(substr($jpeg, 0, 2)."\xFF\xE1".pack('n', \strlen($exif) + 2).$exif.substr($jpeg, 2)));

        self::assertSame([20, 40], [$image->width, $image->height]);
        self::assertStringNotContainsString('Exif', $image->bytes);
    }

    public function testLargeImageIsScaledDownToTheOutputLimit(): void
    {
        $image = new ImageSanitizer()->sanitize($this->file(UploadFixtures::image('png', '5000x2500')));

        self::assertSame([ImageSanitizer::MAX_OUTPUT_SIDE, 2000], [$image->width, $image->height]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rejected(): iterable
    {
        yield 'texte' => ['bonjour', ImageRejected::UNSUPPORTED_TYPE];
        yield 'vide' => ['', ImageRejected::MISSING];
        yield 'SVG' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', ImageRejected::UNSUPPORTED_TYPE];
        yield 'GIF' => ["GIF89a\x01\x00\x01\x00\x80\x00\x00\xFF\xFF\xFF\x00\x00\x00!\xF9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;", ImageRejected::UNSUPPORTED_TYPE];
        yield 'HTML déguisé' => ['<html><script>alert(1)</script></html>', ImageRejected::UNSUPPORTED_TYPE];
        yield 'PNG tronqué' => [substr(UploadFixtures::image('png', '64x64'), 0, 40), ImageRejected::INVALID_IMAGE];
    }

    #[DataProvider('rejected')]
    public function testRejectedContents(string $bytes, string $code): void
    {
        try {
            new ImageSanitizer()->sanitize($this->file($bytes));
            self::fail('Le contenu aurait dû être refusé.');
        } catch (ImageRejected $rejected) {
            self::assertSame($code, $rejected->violationCode);
        }
    }

    public function testTooManyBytesAreRefusedBeforeDecoding(): void
    {
        $this->expectExceptionObject(new ImageRejected(ImageRejected::TOO_LARGE));

        new ImageSanitizer()->sanitize($this->file(UploadFixtures::image('png', '64x64')), 50);
    }

    public function testTooLargeDimensionsAreRefused(): void
    {
        $this->expectExceptionObject(new ImageRejected(ImageRejected::DIMENSIONS_TOO_LARGE));

        new ImageSanitizer()->sanitize($this->file(UploadFixtures::image('png', '6001x10')));
    }

    private function file(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'sanitizer-test-');
        file_put_contents($path, $bytes);
        $this->paths[] = $path;

        return $path;
    }
}
