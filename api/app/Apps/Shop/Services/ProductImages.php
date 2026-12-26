<?php

/**
 * @file ProductImages.php
 * @path app/Apps/Shop/Services/ProductImages.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Files of the images of the products and their variants: storing an upload (converted by ShopImage), a copy for a copied
 *   product, and the conversion of the files stored before the conversion existed.
 * @note A converted file is recognised by its name (PREFIX), so convertOld() can run again at any time.
 * @dependencies ShopImage, ShopProductImage
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopProductImage;
use App\Apps\Shop\Support\ShopImage;
use App\Support\Media\MediaFileException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class ProductImages
{
    /** @description Folder on the public disk. */
    public const FOLDER = 'products/';

    /** @description Start of the name of a converted file. */
    public const PREFIX = 'p-';

    /** @description Longest side (px): the gallery of the detail on a fine display. */
    private const SIDE = 1600;

    /**
     * @description Converts and stores an upload.
     * @param UploadedFile $file Validated upload.
     * @param string $field Request field for the error.
     * @return string Name of the file in FOLDER.
     * @throws MediaFileException When it is no safe still image.
     */
    public static function store(UploadedFile $file, string $field): string
    {
        return self::write((string) file_get_contents($file->getRealPath()), $field);
    }

    /**
     * @description Copies a file for another product.
     * @param string $name File in FOLDER.
     * @return string|null Name of the copy, null = the file is missing.
     */
    public static function copy(string $name): ?string
    {
        $copy = self::PREFIX . Str::uuid() . '.' . pathinfo($name, PATHINFO_EXTENSION);
        $disk = Storage::disk('public');

        return $disk->exists(self::FOLDER . $name) && $disk->copy(self::FOLDER . $name, self::FOLDER . $copy) ? $copy : null;
    }

    /**
     * @description Converts the files stored before - they may carry the place where the photo was taken.
     * @param int $limit Most files of one run.
     * @return array{converted: int, failed: int} Failed = missing or unreadable files, they stay as they are.
     */
    public static function convertOld(int $limit): array
    {
        $result = ['converted' => 0, 'failed' => 0];
        $disk = Storage::disk('public');
        ShopProductImage::withTrashed()->where('image_path', 'not like', self::PREFIX . '%')->orderBy('id')->limit($limit)->get()->each(function (ShopProductImage $image) use (&$result, $disk): void {
            $old = (string) $image->image_path;
            $file = self::FOLDER . basename($old);
            try {
                if (!$disk->exists($file)) {
                    throw new RuntimeException('Missing file.');
                }
                $new = self::write((string) $disk->get($file), 'image');
            } catch (MediaFileException|RuntimeException) {
                $result['failed']++; // counted for the output of the command, a broken file is no error of the shop

                return;
            }
            // No change made by a person: neither the author nor the history of the product moves.
            ShopProductImage::withTrashed()->whereKey($image->id)->toBase()->update(['image_path' => $new]);
            if (!ShopProductImage::withTrashed()->where('image_path', $old)->exists()) {
                $disk->delete($file);
            }
            $result['converted']++;
        });

        return $result;
    }

    /**
     * @description Writes the converted content.
     * @param string $binary Raw image.
     * @param string $field Request field for the error.
     * @return string Name of the file.
     * @throws MediaFileException
     */
    private static function write(string $binary, string $field): string
    {
        $name = self::PREFIX . Str::uuid() . '.webp';
        if (!Storage::disk('public')->put(self::FOLDER . $name, ShopImage::webp($binary, self::SIDE, $field))) {
            throw new RuntimeException('The image could not be stored.');
        }

        return $name;
    }
}
