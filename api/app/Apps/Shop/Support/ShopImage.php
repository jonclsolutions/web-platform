<?php

/**
 * @file ShopImage.php
 * @path app/Apps/Shop/Support/ShopImage.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Turns an uploaded image into the file the e-shop shows: WebP of a sensible size, upright, without the hidden data
 *   of the original (place, time and device of a photo).
 * @dependencies MediaImage (safe decoding)
 */

namespace App\Apps\Shop\Support;

use App\Support\Media\MediaFileException;
use App\Support\Media\MediaImage;

final class ShopImage
{
    /** @description Quality of the stored WebP. */
    private const QUALITY = 82;

    /**
     * @description Converts an image.
     * @param string $binary Raw file (JPG, PNG or WebP).
     * @param int $side Longest side of the result in px; a smaller image is not enlarged.
     * @param string $field Request field for the error.
     * @return string Content of the WebP file.
     * @throws MediaFileException When it is no safe still image.
     */
    public static function webp(string $binary, int $side, string $field = 'image'): string
    {
        $image = MediaImage::decode($binary, $field);
        $scale = min(1, $side / max(imagesx($image), imagesy($image)));
        [$width, $height] = [max(1, (int) round(imagesx($image) * $scale)), max(1, (int) round(imagesy($image) * $scale))];
        $target = imagecreatetruecolor($width, $height);
        // A transparent image stays transparent.
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagecopyresampled($target, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        ob_start();
        imagewebp($target, null, self::QUALITY);

        return (string) ob_get_clean();
    }
}
