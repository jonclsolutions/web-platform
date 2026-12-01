<?php
/**
 * @file MediaImage.php
 * @path app/Support/Media/MediaImage.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Safe decoding of an uploaded image of a media slot (or of a video poster) before
 *   it is re-encoded as WebP (MediaStore):
 *   - only JPG / PNG / WebP by their content (not by the name), no animated WebP / APNG;
 *   - the size is checked BEFORE decoding: at most MAX_SIDE px per side and MAX_PIXELS pixels,
 *     and the decoded image (+ the scaled copies) must fit into the free memory of PHP - a small
 *     file with huge dimensions ("decompression bomb") is refused with 422, never a fatal 500;
 *     for a large image the memory limit of this request is raised to PROCESS_MEMORY_MB first
 *     (as e.g. WordPress does for image processing) - only for an admin upload, never globally;
 *   - the EXIF orientation of a JPEG is applied (a phone photo is stored upright) - the metadata
 *     itself is dropped by the re-encoding.
 * @note GD in the production image counts its pixels into memory_limit (256 MB): a decoded
 *   truecolor image takes 4 bytes per pixel, the scaled copies and a rotation need more. The admin
 *   scales a large image down in the browser before the upload, so these limits matter only for
 *   a direct API upload. `config('media.process_memory_mb')` (default 512, 0 = never raise).
 * @dependencies GD, exif (orientation, optional), MediaFileException.
 */

namespace App\Support\Media;

use GdImage;

final class MediaImage
{
    /** @description Accepted types by their content. */
    public const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** @description Longest accepted side (px) - also ultra-wide wallpapers (e.g. 10240 × 4320). */
    public const MAX_SIDE = 12000;

    /** @description Most accepted pixels - 40 Mpx (an 8K wallpaper 7680 × 4320 = 33 Mpx). */
    public const MAX_PIXELS = 40_000_000;

    /** @description Memory limit of a request processing a large image (MB), see the file header. */
    public const PROCESS_MEMORY_MB = 512;

    /**
     * @description Bytes of memory per pixel needed to decode and process an image: 4 of the
     *   decoded source + a rotated copy of a JPEG + the scaled targets (with a reserve).
     */
    private const BYTES_PER_PIXEL = 10;

    /**
     * @description Decodes an uploaded image after the checks above, turned upright.
     * @param string $binary Raw file.
     * @param string $field Request field (file | poster) for the error.
     * @return GdImage Truecolor image.
     * @throws MediaFileException TYPE, ANIMATED, TOO_LARGE or UNREADABLE.
     */
    public static function decode(string $binary, string $field = 'file'): GdImage
    {
        $info = @getimagesizefromstring($binary);
        $mime = $info['mime'] ?? null;
        if (!$info || !in_array($mime, self::TYPES, true)) {
            throw new MediaFileException(MediaFileException::TYPE, 'The file is not a JPG, PNG or WebP image.', $field);
        }
        if (self::animated($binary, $mime)) {
            throw new MediaFileException(MediaFileException::ANIMATED, 'Animated images are not supported.', $field);
        }
        [$width, $height] = [(int) $info[0], (int) $info[1]];
        if ($width < 1 || $height < 1) {
            throw new MediaFileException(MediaFileException::UNREADABLE, 'The file is not a readable image.', $field);
        }
        $needed = $width * $height * self::BYTES_PER_PIXEL;
        if ($width <= self::MAX_SIDE && $height <= self::MAX_SIDE && $width * $height <= self::MAX_PIXELS && $needed > self::freeMemory()) {
            self::raiseMemory();
        }
        if ($width > self::MAX_SIDE || $height > self::MAX_SIDE || $width * $height > self::MAX_PIXELS || $needed > self::freeMemory()) {
            throw new MediaFileException(MediaFileException::TOO_LARGE, 'The image has too many pixels to be processed.', $field);
        }

        $image = @imagecreatefromstring($binary);
        if (!$image instanceof GdImage) {
            throw new MediaFileException(MediaFileException::UNREADABLE, 'The file is not a readable image.', $field);
        }
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        return $mime === 'image/jpeg' ? self::upright($image, self::orientation($binary)) : $image;
    }

    /**
     * @description Whether the file is an animation: a WebP with the animation flag of its VP8X
     *   chunk, or a PNG with an `acTL` chunk (APNG) before its image data.
     * @param string $binary Raw file.
     * @param string $mime Detected type.
     * @return bool
     */
    public static function animated(string $binary, string $mime): bool
    {
        if ($mime === 'image/webp') {
            // RIFF....WEBPVP8X + chunk size (4) + flags: bit 1 = animation
            return substr($binary, 12, 4) === 'VP8X' && (ord($binary[20] ?? "\0") & 0x02) !== 0;
        }
        if ($mime === 'image/png') {
            $data = strpos($binary, 'IDAT');
            $actl = strpos($binary, 'acTL');

            return $actl !== false && ($data === false || $actl < $data);
        }

        return false;
    }

    /**
     * @description Memory PHP may still allocate (bytes); unlimited = PHP_INT_MAX.
     * @return int
     */
    private static function freeMemory(): int
    {
        $limit = self::memoryLimit();

        return $limit === null ? PHP_INT_MAX : max(0, $limit - memory_get_usage(true));
    }

    /**
     * @description Raises the memory limit of this request to the configured MB (never lowers it).
     * @return void
     */
    private static function raiseMemory(): void
    {
        $target = (int) config('media.process_memory_mb', self::PROCESS_MEMORY_MB) * 1024 ** 2;
        $limit = self::memoryLimit();
        if ($target > 0 && $limit !== null && $limit < $target) {
            ini_set('memory_limit', (string) $target);
        }
    }

    /** @return int|null memory_limit in bytes, null = unlimited. */
    private static function memoryLimit(): ?int
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return null;
        }
        $value = (int) $limit;

        return match (strtolower(substr($limit, -1))) {
            'g' => $value * 1024 ** 3,
            'm' => $value * 1024 ** 2,
            'k' => $value * 1024,
            default => $value,
        };
    }

    /**
     * @description EXIF orientation of a JPEG (1 = upright, also when unknown / without exif).
     * @param string $binary Raw JPEG.
     * @return int 1 … 8.
     */
    private static function orientation(string $binary): int
    {
        if (!function_exists('exif_read_data')) {
            return 1;
        }
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $binary);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);
        $value = (int) ($exif['Orientation'] ?? 1);

        return $value >= 1 && $value <= 8 ? $value : 1;
    }

    /**
     * @description Turns the pixels upright by the EXIF orientation (imagerotate turns
     *   counter-clockwise).
     * @param GdImage $image Decoded JPEG.
     * @param int $orientation EXIF orientation 1 … 8.
     * @return GdImage Upright image.
     */
    private static function upright(GdImage $image, int $orientation): GdImage
    {
        $rotation = match ($orientation) {
            3 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };
        if ($rotation !== 0) {
            $rotated = imagerotate($image, $rotation, 0);
            if ($rotated instanceof GdImage) {
                imagedestroy($image);
                $image = $rotated;
            }
        }
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        return $image;
    }
}
