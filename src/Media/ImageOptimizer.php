<?php

declare(strict_types=1);

namespace SiteBuilder\Components\Media;

use Generator;
use Illuminate\Validation\ValidationException;
use Imagick;
use ImagickException;

final class ImageOptimizer
{
    private const WIDTHS = [320, 640, 960, 1280, 1920, 2560];

    private const MAX_EDGE = 2560;

    private const MAX_PIXELS = 40_000_000;

    public function available(): bool
    {
        return class_exists(Imagick::class) && Imagick::queryFormats('WEBP') !== [];
    }

    /**
     * An empty stream means the image should be served as uploaded to preserve its format or animation.
     *
     * @param  array{0: int, 1: int, mime: string}  $dimensions
     * @return Generator<int, array{width: int, height: int, bytes: string, primary: bool}>
     */
    public function variants(string $file, array $dimensions): Generator
    {
        $mime = $dimensions['mime'];
        if ($mime === 'image/gif' || ($mime === 'image/avif' && Imagick::queryFormats('AVIF') === [])) {
            return;
        }
        $bytes = @file_get_contents($file);
        if ($bytes === false) {
            throw ValidationException::withMessages(['file' => 'The image could not be read. Choose the file again and retry.']);
        }
        if ($this->animated($bytes, $mime)) {
            return;
        }
        if ($dimensions[0] * $dimensions[1] > self::MAX_PIXELS) {
            throw ValidationException::withMessages(['file' => 'This image exceeds 40 megapixels. Choose a smaller image or turn off optimisation.']);
        }

        $image = new Imagick;
        try {
            $image->readImageBlob($bytes);
            unset($bytes);
            if ($image->getNumberImages() > 1) {
                return;
            }
            $image->autoOrient();
            $this->prepareColour($image);
            $lossless = $mime === 'image/png' || $image->getImageAlphaChannel();

            $width = $image->getImageWidth();
            $height = $image->getImageHeight();
            $scale = min(1, self::MAX_EDGE / max($width, $height));
            $largestWidth = max(1, (int) round($width * $scale));
            $largestHeight = max(1, (int) round($height * $scale));
            $widths = [...array_filter(self::WIDTHS, fn (int $size): bool => $size < $largestWidth), $largestWidth];
            foreach ($widths as $targetWidth) {
                $primary = $targetWidth === $largestWidth;
                $targetHeight = $primary ? $largestHeight : max(1, (int) round($height * ($targetWidth / $width)));
                $rendition = clone $image;
                try {
                    if ($targetWidth !== $width || $targetHeight !== $height) {
                        $rendition->resizeImage($targetWidth, $targetHeight, Imagick::FILTER_LANCZOS, 1);
                    }
                    $rendition->setImageFormat('WEBP');
                    $rendition->setOption('webp:lossless', $lossless ? 'true' : 'false');
                    $rendition->setImageCompressionQuality(82);
                    $webp = $rendition->getImageBlob();
                } finally {
                    $rendition->clear();
                }
                $encoded = @getimagesizefromstring($webp);
                if ($encoded === false || $encoded[0] !== $targetWidth || $encoded[1] !== $targetHeight || $encoded['mime'] !== 'image/webp') {
                    throw ValidationException::withMessages(['file' => 'The WebP version could not be created. Retry or turn off optimisation.']);
                }

                yield ['width' => $targetWidth, 'height' => $targetHeight, 'bytes' => $webp, 'primary' => $primary];
            }
        } catch (ImagickException) {
            throw ValidationException::withMessages(['file' => 'The image could not be optimised. Try another file or turn off optimisation.']);
        } finally {
            $image->clear();
        }
    }

    private function prepareColour(Imagick $image): void
    {
        $profile = $image->getImageProfiles('icc')['icc'] ?? null;
        $image->stripImage();
        if ($profile !== null && substr($profile, 16, 4) === 'RGB ') {
            $image->setImageProfile('icc', $profile);

            return;
        }
        if ($image->getImageColorspace() !== Imagick::COLORSPACE_SRGB) {
            $image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
        }
    }

    private function animated(string $bytes, string $mime): bool
    {
        return match ($mime) {
            'image/png' => $this->animatedPng($bytes),
            'image/webp' => isset($bytes[20]) && substr($bytes, 12, 4) === 'VP8X' && (ord($bytes[20]) & 0x02) !== 0,
            'image/avif' => $this->animatedAvif($bytes),
            default => false,
        };
    }

    private function animatedPng(string $bytes): bool
    {
        // APNG declares its animation before the first image-data chunk.
        $length = strlen($bytes);
        for ($offset = 8; $offset + 12 <= $length;) {
            $type = substr($bytes, $offset + 4, 4);
            if ($type === 'IDAT' || $type === 'IEND') {
                return false;
            }
            if ($type === 'acTL') {
                return true;
            }
            $offset += 12 + unpack('N', $bytes, $offset)[1];
        }

        return false;
    }

    private function animatedAvif(string $bytes): bool
    {
        if (strlen($bytes) < 16 || substr($bytes, 4, 4) !== 'ftyp') {
            return false;
        }
        if (substr($bytes, 8, 4) === 'avis') {
            return true;
        }
        $length = min(strlen($bytes), unpack('N', $bytes)[1]);
        for ($offset = 16; $offset + 4 <= $length; $offset += 4) {
            if (substr($bytes, $offset, 4) === 'avis') {
                return true;
            }
        }

        return false;
    }
}
