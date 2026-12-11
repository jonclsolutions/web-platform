<?php
/**
 * @file MediaSlot.php
 * @path app/Support/Media/MediaSlot.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One place of a public page whose image / video the admin may change (a "slot"),
 *   declared by its application (AppManifest::mediaSlots()). The page keeps its layout and CSS -
 *   only the file changes; without an upload it shows its default file (`default`, an asset of the
 *   frontend).
 *   - `image`: JPG / PNG / WebP up to `max_kb`, stored as WebP in `widths` (never wider than the
 *     upload) - the `srcset` of the page; `width` × `height` = the shape of the place (the admin
 *     shows it, the page crops as before).
 *   - `video`: MP4 / WebM up to `max_kb` with an optional poster image (WebP, POSTER_WIDTH).
 * @usage `MediaSlot::of('home.hero', ['type' => 'image', 'page' => 'home', 'width' => 1600, 'height' => 971,
 *   'widths' => [800, 1600, 2400], 'default' => 'assets/…'])`.
 * @dependencies none
 */

namespace App\Support\Media;

use InvalidArgumentException;

final class MediaSlot
{
    /** @description Image slot. */
    public const IMAGE = 'image';

    /** @description Video slot. */
    public const VIDEO = 'video';

    /** @description Largest image upload by default (KB). */
    public const IMAGE_MAX_KB = 10240;

    /**
     * @description Largest video upload by default (KB) - 100 MB, the limit of the server
     *   (deploy/docker/php/zz-app.ini upload_max_filesize 100M, post_max_size 110M with the poster;
     *   Caddy lets 110 MB through only to POST /api/media/*, every other request stays at 26 MB).
     */
    public const VIDEO_MAX_KB = 102400;

    /** @description Largest poster image of a video (KB) - with the video within post_max_size. */
    public const POSTER_MAX_KB = 5120;

    /** @description Width of the poster image of a video (px). */
    public const POSTER_WIDTH = 1280;

    /**
     * @param string $key Key of the slot (`home.hero`).
     * @param string $type IMAGE | VIDEO.
     * @param string $page Page of the website it is on (admin groups by it).
     * @param int $width Width of the place (px, the shape and the largest useful width).
     * @param int $height Height of the place (px).
     * @param list<int> $widths Image widths stored for the `srcset` (ascending).
     * @param int $maxKb Largest upload (KB).
     * @param string|null $default Default file of the page (frontend asset), null = nothing (a placeholder).
     * @param string $crop Which part of an image of another shape the page keeps: center | top
     *   (the CSS object-position of the page; the admin previews the same crop).
     * @param bool $lossless Store the image as lossless WebP (declaration `'lossless' => true`) -
     *   for screenshots of an interface, whose small text and thin lines a lossy encoding blurs;
     *   photos stay lossy (much smaller files).
     */
    private function __construct(
        public readonly string $key,
        public readonly string $type,
        public readonly string $page,
        public readonly int $width,
        public readonly int $height,
        public readonly array $widths,
        public readonly int $maxKb,
        public readonly ?string $default,
        public readonly string $crop = 'center',
        public readonly bool $lossless = false,
    ) {}

    /**
     * @description Slot from its declaration in a manifest.
     * @param string $key Key.
     * @param array<string, mixed> $definition Declaration.
     * @return self
     * @throws InvalidArgumentException For an invalid declaration (a mistake in the code).
     */
    public static function of(string $key, array $definition): self
    {
        $type = (string) ($definition['type'] ?? '');
        if (!in_array($type, [self::IMAGE, self::VIDEO], true) || !preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)*$/', $key)) {
            throw new InvalidArgumentException("Invalid media slot '{$key}'.");
        }
        $width = (int) ($definition['width'] ?? 0);
        $height = (int) ($definition['height'] ?? 0);
        $widths = array_values(array_map('intval', (array) ($definition['widths'] ?? [$width])));
        sort($widths);

        return new self(
            $key,
            $type,
            (string) ($definition['page'] ?? ''),
            $width,
            $height,
            $type === self::IMAGE ? $widths : [],
            (int) ($definition['max_kb'] ?? ($type === self::VIDEO ? self::VIDEO_MAX_KB : self::IMAGE_MAX_KB)),
            isset($definition['default']) ? (string) $definition['default'] : null,
            ($definition['crop'] ?? 'center') === 'top' ? 'top' : 'center',
            $type === self::IMAGE && ($definition['lossless'] ?? false) === true,
        );
    }

    /**
     * @description The declaration for the admin (what to upload).
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'type' => $this->type,
            'page' => $this->page,
            'width' => $this->width,
            'height' => $this->height,
            'max_kb' => $this->maxKb,
            'default' => $this->default,
            'crop' => $this->crop,
            // the admin keeps a scaled image lossless too (PNG instead of a lossy WebP)
            'lossless' => $this->lossless,
            // the widest stored width - the admin scales a larger image down to it before the upload
            'max_width' => $this->type === self::IMAGE ? (int) max($this->widths ?: [$this->width]) : $this->width,
        ];
    }
}
