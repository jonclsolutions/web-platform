<?php

/**
 * @file CategoryImage.php
 * @path app/Apps/Shop/Services/CategoryImage.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Image of a category for the tiles of the catalogue: decoded, scaled down and saved again as WebP - the metadata of the photo (place, device) go away with it.
 * @dependencies MediaImage, ShopCategory, public disk
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopCategory;
use App\Apps\Shop\Support\ShopImage;
use App\Support\Media\MediaFileException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class CategoryImage
{
    /** @description Folder on the public disk. */
    public const FOLDER = 'categories';

    /** @description Largest upload (kB), the same as an image of a product. */
    public const MAX_KB = 5120;

    /** @description Longest side of the stored image (px) - the tiles are small, sharp also on a fine display. */
    private const SIDE = 480;

    /**
     * @description Stores an image and drops the one before.
     * @param ShopCategory $category Category.
     * @param UploadedFile $file Validated upload.
     * @return void
     * @throws MediaFileException When it is no safe still image.
     */
    public static function store(ShopCategory $category, UploadedFile $file): void
    {
        $content = ShopImage::webp((string) file_get_contents($file->getRealPath()), self::SIDE);
        $path = self::FOLDER . '/' . Str::uuid() . '.webp';
        if (! Storage::disk('public')->put($path, $content)) {
            throw new RuntimeException('The image could not be stored.');
        }
        try {
            self::change($category, $path);
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($path);
            throw $e;
        }
    }

    /**
     * @description Writes the new file (null = no image) and deletes the one before.
     * @param ShopCategory $category Category.
     * @param string|null $path New file.
     * @return void
     */
    public static function change(ShopCategory $category, ?string $path): void
    {
        $before = $category->image_path;
        $category->update(['image_path' => $path]);
        self::deleteFile($before);
    }

    /**
     * @description Deletes a file of a category; never anything outside their folder.
     * @param string|null $path File on the public disk.
     * @return void
     */
    public static function deleteFile(?string $path): void
    {
        if ($path && preg_match('~^' . self::FOLDER . '/[\w-]+\.webp$~', $path)) {
            Storage::disk('public')->delete($path);
        }
    }
}
