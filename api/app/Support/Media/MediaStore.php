<?php
/**
 * @file MediaStore.php
 * @path app/Support/Media/MediaStore.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Media of the public pages changed in the admin (core_media): the slots of an
 *   application (AppManifest::mediaSlots()), storing an upload, going back to the default file and
 *   what the pages / the admin get.
 *   - Image: checked and decoded safely (MediaImage - size limits before decoding, EXIF orientation
 *     applied) and re-encoded as WebP in every width of the slot (never wider than the upload) -
 *     only the pixels are kept, EXIF / GPS metadata and anything hidden in the file are dropped.
 *     SVG is never accepted (it may carry a script).
 *   - Video: MP4 / WebM without transcoding, its metadata (GPS, device, time) blanked first
 *     (MediaVideo); its poster as a WebP image.
 *   - A failed store deletes the files it wrote; the row of a slot is written locked (two uploads
 *     of one slot at the same time); storage:prune-orphans removes files left without a row.
 *   - Every file name is random, so a browser never shows a cached old file; the previous files are
 *     deleted when a new one is stored or the slot goes back to its default.
 * @dependencies GD (imagecreatefromstring, imagewebp); public disk (served at /storage); AppRegistry;
 *   App\Models\Core\CoreMedia, MediaImage (safe decoding), MediaVideo (metadata), MediaFileException.
 */

namespace App\Support\Media;

use App\Models\Core\CoreMedia;
use App\Support\Apps\AppRegistry;
use App\Support\Time\AppTime;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class MediaStore
{
    /** @description Disk of the media (public - the website shows them to everybody). */
    public const DISK = 'public';

    /** @description Folder of the media on DISK (`media/{module}/…`). */
    public const FOLDER = 'media';

    /** @description WebP quality of the stored images (a lossless slot: IMG_WEBP_LOSSLESS). */
    private const QUALITY = 82;

    /**
     * @description Slots of an application.
     * @param string $module Application id.
     * @return array<string, MediaSlot> Key => slot (empty for an unknown application / none).
     */
    public static function slots(string $module): array
    {
        $app = AppRegistry::app($module);
        $slots = [];
        foreach ($app?->mediaSlots() ?? [] as $key => $definition) {
            $slots[$key] = MediaSlot::of($key, $definition);
        }

        return $slots;
    }

    /**
     * @description Stores an image as the medium of a slot (replaces the previous one).
     * @param string $module Application id.
     * @param MediaSlot $slot Image slot.
     * @param UploadedFile $file Validated upload (JPG / PNG / WebP).
     * @param int|null $userId Admin who uploaded it.
     * @return CoreMedia
     * @throws MediaFileException When the file is not a safe decodable still image (MediaImage) or
     *   another upload of the slot is being saved.
     */
    public static function storeImage(string $module, MediaSlot $slot, UploadedFile $file, ?int $userId): CoreMedia
    {
        $source = MediaImage::decode((string) file_get_contents($file->getRealPath()));
        $base = self::basePath($module, $slot);
        $originalWidth = imagesx($source);
        $variants = [];
        try {
            foreach ($slot->widths as $width) {
                $target = min($width, $originalWidth);
                if (isset($variants[$target])) {
                    continue;
                }
                [$binary] = self::webp($source, $target, $slot->lossless);
                $path = "{$base}-{$target}.webp";
                Storage::disk(self::DISK)->put($path, $binary);
                $variants[$target] = $path;
            }
        } catch (Throwable $e) {
            self::deleteFiles($variants);
            throw $e;
        }
        ksort($variants);
        // the main file: the widest one up to the width of the place (the `src` of the page)
        $main = null;
        foreach ($variants as $width => $path) {
            if ($main === null || $width <= $slot->width) {
                $main = $width;
            }
        }
        $height = (int) round(imagesy($source) * $main / $originalWidth);
        imagedestroy($source);

        return self::save($module, $slot, array_values($variants), [
            'type' => MediaSlot::IMAGE,
            'path' => $variants[$main],
            'variants' => $variants,
            'poster_path' => null,
            'width' => $main,
            'height' => $height,
            'size_bytes' => (int) $file->getSize(),
            'updated_by' => $userId,
        ]);
    }

    /**
     * @description Stores a video (and its poster when given) as the medium of a slot; a new
     *   poster alone replaces the poster of the stored video. A new video without a poster drops
     *   the poster of the previous video (it showed a frame of another video). The metadata of
     *   the video (GPS, device, time) is removed before it is stored (MediaVideo).
     * @param string $module Application id.
     * @param MediaSlot $slot Video slot.
     * @param UploadedFile|null $video Validated MP4 / WebM (null = only a new poster).
     * @param UploadedFile|null $poster Validated poster image (JPG / PNG / WebP).
     * @param int|null $userId Admin who uploaded it.
     * @return CoreMedia
     * @throws MediaFileException When the poster is not a safe image, there is no video for a
     *   poster, the video cannot be cleaned or another upload of the slot is being saved.
     */
    public static function storeVideo(string $module, MediaSlot $slot, ?UploadedFile $video, ?UploadedFile $poster, ?int $userId): CoreMedia
    {
        $current = CoreMedia::where('module', $module)->where('slot_key', $slot->key)->first();
        if (!$video && !$current) {
            throw new MediaFileException(MediaFileException::NO_VIDEO, 'There is no video for the poster.', 'poster');
        }
        $posterSource = $poster ? MediaImage::decode((string) file_get_contents($poster->getRealPath()), 'poster') : null;
        $mime = $video?->getMimeType();
        if ($video) {
            MediaVideo::clean($video->getRealPath(), (string) $mime);
        }

        $base = self::basePath($module, $slot);
        $written = [];
        // a new video without its own poster does not keep the poster of the previous video
        $posterPath = $video ? null : $current?->poster_path;
        $path = $current?->path;
        $size = $current?->size_bytes ?? 0;
        try {
            if ($posterSource) {
                [$binary] = self::webp($posterSource, min(MediaSlot::POSTER_WIDTH, imagesx($posterSource)));
                imagedestroy($posterSource);
                $posterPath = "{$base}-poster.webp";
                Storage::disk(self::DISK)->put($posterPath, $binary);
                $written[] = $posterPath;
            }
            if ($video) {
                $path = "{$base}." . ($mime === 'video/webm' ? 'webm' : 'mp4');
                Storage::disk(self::DISK)->putFileAs(dirname($path), $video, basename($path));
                $written[] = $path;
                $size = (int) $video->getSize();
            }
        } catch (Throwable $e) {
            self::deleteFiles($written);
            throw $e;
        }

        return self::save($module, $slot, $written, [
            'type' => MediaSlot::VIDEO,
            'path' => $path,
            'variants' => null,
            'poster_path' => $posterPath,
            'width' => $slot->width,
            'height' => $slot->height,
            'size_bytes' => $size,
            'updated_by' => $userId,
        ]);
    }

    /**
     * @description Back to the default file of the page: the row and its files are deleted.
     * @param string $module Application id.
     * @param string $key Key of the slot.
     * @return bool Whether something was deleted.
     */
    public static function reset(string $module, string $key): bool
    {
        $media = CoreMedia::where('module', $module)->where('slot_key', $key)->first();
        if (!$media) {
            return false;
        }
        $files = self::filesOf($media);
        $media->delete();
        self::deleteFiles($files);

        return true;
    }

    /**
     * @description Stored media of an application by slot (only slots that still exist).
     * @param string $module Application id.
     * @return array<string, array<string, mixed>> Key => payload().
     */
    public static function payloads(string $module): array
    {
        $slots = self::slots($module);
        $result = [];
        foreach (CoreMedia::where('module', $module)->get() as $media) {
            if (isset($slots[$media->slot_key])) {
                $result[$media->slot_key] = self::payload($media);
            }
        }

        return $result;
    }

    /**
     * @description What a page / the admin gets about a stored medium: paths on the public disk
     *   (the page builds `/storage/<path>`), the widths of an image (`srcset`), the poster of a video.
     * @param CoreMedia $media Stored medium.
     * @return array<string, mixed>
     */
    public static function payload(CoreMedia $media): array
    {
        $variants = [];
        foreach ((array) $media->variants as $width => $path) {
            $variants[] = ['width' => (int) $width, 'path' => $path];
        }

        return [
            'type' => $media->type,
            'path' => $media->path,
            'variants' => $variants,
            'poster_path' => $media->poster_path,
            'width' => $media->width,
            'height' => $media->height,
            'size_bytes' => $media->size_bytes,
            'updated_at' => AppTime::api($media->updated_at),
        ];
    }

    /**
     * @description Saves the row of a slot (locked, so two uploads of one slot at the same time
     *   follow each other) and deletes the files of the previous medium that the new one no
     *   longer uses (a video kept with a new poster stays). When the row cannot be written, the
     *   new files are deleted - no file stays without its row.
     * @param string $module Application id.
     * @param MediaSlot $slot Slot.
     * @param list<string> $written Files written for the new medium.
     * @param array<string, mixed> $values Columns.
     * @return CoreMedia
     * @throws MediaFileException BUSY when a parallel first upload of the slot won the race twice.
     */
    private static function save(string $module, MediaSlot $slot, array $written, array $values): CoreMedia
    {
        try {
            [$media, $previous] = self::writeRow($module, $slot, $values);
        } catch (UniqueConstraintViolationException) {
            // a parallel first upload created the row in the meantime - now it is an update
            try {
                [$media, $previous] = self::writeRow($module, $slot, $values);
            } catch (UniqueConstraintViolationException) {
                self::deleteFiles($written);
                throw new MediaFileException(MediaFileException::BUSY, 'Another upload of this media slot is being saved.');
            }
        } catch (Throwable $e) {
            self::deleteFiles($written);
            throw $e;
        }
        self::deleteFiles(array_diff($previous, self::filesOf($media)));

        return $media;
    }

    /**
     * @description Writes the row of a slot in a transaction with the row locked.
     * @param string $module Application id.
     * @param MediaSlot $slot Slot.
     * @param array<string, mixed> $values Columns.
     * @return array{0: CoreMedia, 1: list<string>} The row and the files of its previous medium.
     */
    private static function writeRow(string $module, MediaSlot $slot, array $values): array
    {
        return DB::transaction(function () use ($module, $slot, $values) {
            $media = CoreMedia::where('module', $module)->where('slot_key', $slot->key)->lockForUpdate()->first()
                ?? new CoreMedia(['module' => $module, 'slot_key' => $slot->key]);
            $previous = $media->exists ? self::filesOf($media) : [];
            $media->fill($values)->save();

            return [$media, $previous];
        });
    }

    /**
     * @description Every file referenced by a stored medium (storage:prune-orphans keeps them).
     * @return list<string> Paths on DISK.
     */
    public static function knownFiles(): array
    {
        $files = [];
        foreach (CoreMedia::query()->cursor() as $media) {
            array_push($files, ...self::filesOf($media));
        }

        return $files;
    }

    /**
     * @param CoreMedia $media Medium.
     * @return list<string> Every file of it.
     */
    private static function filesOf(CoreMedia $media): array
    {
        return array_values(array_unique(array_filter([$media->path, $media->poster_path, ...array_values((array) $media->variants)])));
    }

    /**
     * @description Deletes files of the media folder (anything outside it is never touched).
     * @param iterable<string> $paths Paths on DISK.
     * @return void
     */
    private static function deleteFiles(iterable $paths): void
    {
        foreach ($paths as $path) {
            if (is_string($path) && str_starts_with($path, self::FOLDER . '/') && !str_contains($path, '..')) {
                Storage::disk(self::DISK)->delete($path);
            }
        }
    }

    /**
     * @param string $module Application id.
     * @param MediaSlot $slot Slot.
     * @return string Random base of the new files (`media/web/home-hero-<random>`).
     */
    private static function basePath(string $module, MediaSlot $slot): string
    {
        return self::FOLDER . '/' . $module . '/' . str_replace(['.', '_'], '-', $slot->key) . '-' . Str::lower(Str::random(12));
    }

    /**
     * @description Scales an image to a width (aspect ratio kept) and encodes it as WebP.
     * @param \GdImage $source Decoded image.
     * @param int $width Target width (px, at most the width of the source).
     * @param bool $lossless Lossless WebP (a slot for screenshots) instead of QUALITY.
     * @return array{0: string, 1: int} WebP binary and its height.
     */
    private static function webp(\GdImage $source, int $width, bool $lossless = false): array
    {
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $width = max(1, min($width, $sourceWidth));
        $height = max(1, (int) round($sourceHeight * $width / $sourceWidth));
        $target = imagecreatetruecolor($width, $height);
        // transparent PNG / WebP stay transparent
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight);
        ob_start();
        imagewebp($target, null, $lossless ? IMG_WEBP_LOSSLESS : self::QUALITY);
        $binary = (string) ob_get_clean();
        imagedestroy($target);

        return [$binary, $height];
    }
}
