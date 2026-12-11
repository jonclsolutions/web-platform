<?php

/**
 * @file MediaGalleryApp.php
 * @path api/tests/Support/Media/MediaGalleryApp.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Test application `gallery` with media of its public pages (an image slot cropped
 *   from the top in three widths, a portrait image, a video and a wide image) - the core media
 *   tests (CoreMediaController, MediaStore) never need an installed application, so any
 *   application may be removed (tests/module_removal/check.sh).
 * @dependencies AppManifest, CoreLog (its log), AppRegistry (registered via config apps.apps -
 *   MediaGalleryApp::register()).
 */

namespace Tests\Support\Media;

use App\Models\Core\CoreLog;
use App\Support\Apps\AppManifest;

/**
 * @description Test application with four media slots and its own media permissions.
 */
final class MediaGalleryApp extends AppManifest
{
    /** @var string Permission to see the media. */
    public const VIEW = 'gallery-media-view';

    /** @var string Permission to change the media. */
    public const UPDATE = 'gallery-media-update';

    /** @var array<string, array<string, mixed>> The slots (the shape of AppManifest::mediaSlots()). */
    public const SLOTS = [
        'home.hero' => ['type' => 'image', 'page' => 'home', 'width' => 1600, 'height' => 971, 'widths' => [800, 1600, 2400], 'crop' => 'top', 'default' => 'assets/images/home/hero.webp'],
        'home.story_1' => ['type' => 'image', 'page' => 'home', 'width' => 780, 'height' => 1040, 'widths' => [400, 780], 'default' => 'assets/images/home/story.png'],
        'home.demo_video' => ['type' => 'video', 'page' => 'home', 'width' => 1280, 'height' => 720, 'default' => null],
        'services.main' => ['type' => 'image', 'page' => 'services', 'width' => 1600, 'height' => 700, 'widths' => [800, 1600], 'lossless' => true, 'default' => 'assets/images/services/main.svg'],
    ];

    /**
     * @description Registers this application (with the given others) as the only installed ones.
     * @param array<int, class-string<AppManifest>> $others Further test applications.
     * @return void
     */
    public static function register(array $others = []): void
    {
        config(['apps.apps' => [self::class, ...$others], 'apps.enabled' => []]);
    }

    /** @description Test id. */
    public function id(): string
    {
        return 'gallery';
    }

    /** @description Test tab permission. */
    public function tabPermission(): string
    {
        return self::VIEW;
    }

    /** @description The core log (the media changes are logged there). */
    public function logModel(): string
    {
        return CoreLog::class;
    }

    /** @description See AppManifest::mediaSlots(). */
    public function mediaSlots(): array
    {
        return self::SLOTS;
    }

    /** @description See AppManifest::mediaPermissions(). */
    public function mediaPermissions(): ?array
    {
        return ['view' => self::VIEW, 'update' => self::UPDATE];
    }
}
