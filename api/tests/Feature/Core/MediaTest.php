<?php

/**
 * @file MediaTest.php
 * @path api/tests/Feature/Core/MediaTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the media of the public pages (CoreMediaController, MediaStore)
 *   on test applications: the slots of an application with the stored files, an image re-encoded
 *   as WebP in the widths of the slot (never wider than the upload, no metadata), a video with its
 *   poster, a new poster alone, back to the default (files deleted), the permissions of the
 *   application, invalid files (SVG, too large, wrong type), the public list, an application ready
 *   without media and an application without media management, the log of the application. The
 *   media of the real applications are tested by them (e.g. WebMediaTest).
 * @dependencies Tests\TestCase (InteractsWithAccounts), Storage::fake('public'), GD (test images),
 *   the test applications MediaGalleryApp (4 slots), MediaReadyApp (no slots), MedialessApp (no
 *   media management) - no installed application needed.
 */

namespace Tests\Feature\Core;

use App\Models\Core\CoreLog;
use App\Models\Core\CoreMedia;
use App\Support\Apps\AppManifest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Media\MediaGalleryApp;
use Tests\TestCase;

/**
 * @description Media of the public pages.
 */
class MediaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        MediaGalleryApp::register([MediaReadyApp::class, MedialessApp::class]);
    }

    /**
     * @description A real PNG of a size (with a text chunk - like metadata that must be dropped).
     * @param int $width Width.
     * @param int $height Height.
     * @return UploadedFile
     */
    private function png(int $width, int $height, string $name = 'photo.png'): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 120, 80, 200));
        ob_start();
        imagepng($image);
        $binary = (string) ob_get_clean();
        imagedestroy($image);
        $path = tempnam(sys_get_temp_dir(), 'media') . '.png';
        file_put_contents($path, $binary);

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    /**
     * @description The editor of an application lists its slots with what to upload and the
     *   stored media; an image is stored as WebP in the widths of the slot (2000 px upload of
     *   home.hero → 800, 1600, 2000; the main file 1600), the public list and the next index bring
     *   it; the previous files are deleted by a new upload; the change is in the log of the
     *   application.
     * @input Account with the update permission of gallery; GET media/gallery; POST home.hero
     *   2000×1214 PNG twice.
     * @output 4 slots (home.hero image 1600×971 with its default, no media); variants 800/1600/2000,
     *   path the 1600 one, WebP files; second upload deletes the first files; public data path; log.
     */
    public function test_an_image_is_stored_in_the_widths_of_its_slot(): void
    {
        $this->signIn($this->userWith([MediaGalleryApp::UPDATE]));
        $index = $this->getJson('/api/media/gallery')->assertOk();
        $this->assertCount(4, $index->json('data.slots'));
        $this->assertSame(['key' => 'home.hero', 'type' => 'image', 'page' => 'home', 'width' => 1600, 'height' => 971, 'max_kb' => 10240,
            'default' => 'assets/images/home/hero.webp', 'crop' => 'top', 'lossless' => false, 'max_width' => 2400, 'media' => null], $index->json('data.slots.0'));
        $this->assertSame('center', $index->json('data.slots.1.crop'));
        $this->assertTrue($index->json('data.can_update'));

        $first = $this->post('/api/media/gallery/home.hero', ['file' => $this->png(2000, 1214)])->assertOk()->json('data.media');
        $this->assertSame([800, 1600, 2000], array_column($first['variants'], 'width'));
        $this->assertSame($first['variants'][1]['path'], $first['path']);
        $this->assertSame([1600, 971], [$first['width'], $first['height']]);
        foreach ($first['variants'] as $variant) {
            $this->assertStringStartsWith('media/gallery/home-hero-', $variant['path']);
            $this->assertSame('RIFF', substr(Storage::disk('public')->get($variant['path']), 0, 4), 'stored as WebP');
        }

        $second = $this->post('/api/media/gallery/home.hero', ['file' => $this->png(700, 425)])->assertOk()->json('data.media');
        $this->assertSame([700], array_column($second['variants'], 'width'), 'never wider than the upload');
        foreach ($first['variants'] as $variant) {
            Storage::disk('public')->assertMissing($variant['path']);
        }
        $this->assertSame($second['path'], $this->getJson('/api/public/media/gallery')->assertOk()->json('data')['home.hero']['path']);
        $this->assertSame(1, CoreMedia::count());
        $this->assertTrue(CoreLog::where('description', "Uploaded the image of the media slot 'home.hero'")->exists());
    }

    /**
     * @description A slot declared `lossless` (screenshots) stores lossless WebP; an ordinary slot
     *   a lossy one; the admin learns which (to keep a scaled image lossless too).
     * @input services.main (lossless) and home.hero (lossy) - the same 1600×700 PNG.
     * @output services.main: lossless true, files with the VP8L chunk; home.hero: no VP8L chunk.
     */
    public function test_a_lossless_slot_stores_lossless_webp(): void
    {
        $this->signIn($this->userWith([MediaGalleryApp::UPDATE]));
        $slots = collect($this->getJson('/api/media/gallery')->assertOk()->json('data.slots'))->keyBy('key');
        $this->assertTrue($slots['services.main']['lossless']);
        $this->assertFalse($slots['home.hero']['lossless']);

        $chunk = fn (string $path) => substr((string) Storage::disk('public')->get($path), 12, 4);
        $lossless = $this->post('/api/media/gallery/services.main', ['file' => $this->png(1600, 700)])->assertOk()->json('data.media');
        foreach ($lossless['variants'] as $variant) {
            $this->assertSame('VP8L', $chunk($variant['path']), 'lossless WebP');
        }
        $lossy = $this->post('/api/media/gallery/home.hero', ['file' => $this->png(1600, 700)])->assertOk()->json('data.media');
        $this->assertNotSame('VP8L', $chunk($lossy['path']));
    }

    /**
     * @description A video with its poster; later a new poster alone keeps the video; back to the
     *   default deletes every file; a poster without a video is refused.
     * @input POST home.demo_video poster alone (no video yet); video mp4 + poster; poster alone; DELETE.
     * @output 422; mp4 + poster WebP; same video path, new poster, old poster deleted; files gone, row gone.
     */
    public function test_a_video_with_its_poster(): void
    {
        $this->signIn($this->userWith([MediaGalleryApp::UPDATE]));
        $this->post('/api/media/gallery/home.demo_video', ['poster' => $this->png(1600, 900)])->assertStatus(422);

        $video = $this->file('demo.mp4', $this->mp4());
        $media = $this->post('/api/media/gallery/home.demo_video', ['file' => $video, 'poster' => $this->png(1600, 900)])->assertOk()->json('data.media');
        $this->assertStringEndsWith('.mp4', $media['path']);
        Storage::disk('public')->assertExists([$media['path'], $media['poster_path']]);

        $again = $this->post('/api/media/gallery/home.demo_video', ['poster' => $this->png(1280, 720)])->assertOk()->json('data.media');
        $this->assertSame($media['path'], $again['path']);
        $this->assertNotSame($media['poster_path'], $again['poster_path']);
        Storage::disk('public')->assertMissing($media['poster_path']);
        Storage::disk('public')->assertExists($media['path']);

        $this->deleteJson('/api/media/gallery/home.demo_video')->assertOk()->assertJsonPath('data.media', null);
        Storage::disk('public')->assertMissing([$again['path'], $again['poster_path']]);
        $this->assertSame(0, CoreMedia::count());
    }

    /**
     * @description Invalid files are refused: SVG (may carry a script), a text file named .png, an
     *   image over the KB of the slot, a video in an image slot, an image in the video slot, an
     *   unknown slot.
     * @input POST with each file.
     * @output 422 ×5 with the error codes MEDIA_FILE_TYPE / MEDIA_FILE_SIZE (the admin translates
     *   them) and the field; 404; nothing stored.
     */
    public function test_invalid_files_are_refused(): void
    {
        $this->signIn($this->userWith([MediaGalleryApp::UPDATE]));
        $svg = UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->post('/api/media/gallery/services.main', ['file' => $svg], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error_code', 'MEDIA_FILE_TYPE')->assertJsonPath('field', 'file');
        $fake = UploadedFile::fake()->createWithContent('x.png', 'not an image');
        $this->post('/api/media/gallery/services.main', ['file' => $fake], ['Accept' => 'application/json'])->assertJsonPath('error_code', 'MEDIA_FILE_TYPE');
        $this->post('/api/media/gallery/services.main', ['file' => UploadedFile::fake()->image('big.png', 100, 100)->size(10241)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error_code', 'MEDIA_FILE_SIZE');
        $this->post('/api/media/gallery/services.main', ['file' => $this->file('v.mp4', $this->mp4())], ['Accept' => 'application/json'])->assertJsonPath('error_code', 'MEDIA_FILE_TYPE');
        $this->post('/api/media/gallery/home.demo_video', ['file' => $this->png(100, 100)], ['Accept' => 'application/json'])->assertJsonPath('error_code', 'MEDIA_FILE_TYPE');
        $this->post('/api/media/gallery/home.nothing', ['file' => $this->png(100, 100)], ['Accept' => 'application/json'])->assertNotFound();
        $this->assertSame(0, CoreMedia::count());
    }

    /**
     * @description Permissions of the application: view lists (can_update false), only update
     *   changes (403 + a denied log line), another application's permission does not help, a guest
     *   gets 401; the sysadmin may everything; an application with media management but no slots
     *   is ready without media; an application without media management is 404 (admin and public).
     * @input view-only / account of the ready application / guest / sysadmin requests.
     * @output as described.
     */
    public function test_permissions_and_applications(): void
    {
        $this->getJson('/api/media/gallery')->assertUnauthorized();

        $this->signIn($this->userWith([MediaGalleryApp::VIEW]));
        $this->getJson('/api/media/gallery')->assertOk()->assertJsonPath('data.can_update', false);
        $this->post('/api/media/gallery/home.hero', ['file' => $this->png(100, 60)], ['Accept' => 'application/json'])->assertForbidden();
        $this->deleteJson('/api/media/gallery/home.hero')->assertForbidden();
        $this->assertTrue(CoreLog::where('event_type', 'update_denied')->exists());

        $this->signIn($this->userWith(['ready-media-update']));
        $this->getJson('/api/media/gallery')->assertForbidden();
        $this->getJson('/api/media/ready')->assertOk()->assertJsonPath('data.slots', [])->assertJsonPath('data.can_update', true);

        $this->signIn($this->sysadmin());
        $this->post('/api/media/gallery/home.story_1', ['file' => $this->png(300, 400)])->assertOk();
        $this->getJson('/api/media/plain')->assertNotFound();
        $this->getJson('/api/public/media/plain')->assertNotFound();
        $this->getJson('/api/public/media/ready')->assertOk()->assertExactJson(['data' => []]);
        $this->assertArrayNotHasKey('size_bytes', $this->getJson('/api/public/media/gallery')->json('data')['home.story_1']);
    }

    /**
     * @description A real upload of a content (its type is read from the content, as on the server).
     * @param string $name File name.
     * @param string $content Content.
     * @return UploadedFile
     */
    private function file(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'media');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    /** @return string Smallest walkable MP4 (ftyp + moov with mvhd + mdat) - recognised as video/mp4. */
    private function mp4(): string
    {
        $mvhd = pack('N', 108) . 'mvhd' . str_repeat("\0", 100);

        return pack('N', 24) . 'ftypisom' . pack('N', 512) . 'isomiso2'
            . pack('N', 8 + strlen($mvhd)) . 'moov' . $mvhd
            . pack('N', 72) . 'mdat' . str_repeat("\0", 64);
    }
}

/**
 * @description Test application with media management but no slots (ready without media).
 */
final class MediaReadyApp extends AppManifest
{
    /** @description Test id. */
    public function id(): string
    {
        return 'ready';
    }

    /** @description Test tab permission. */
    public function tabPermission(): string
    {
        return 'ready-media-view';
    }

    /** @description The core log (any log model). */
    public function logModel(): string
    {
        return CoreLog::class;
    }

    /** @description See AppManifest::mediaPermissions() - no slots yet. */
    public function mediaPermissions(): ?array
    {
        return ['view' => 'ready-media-view', 'update' => 'ready-media-update'];
    }
}

/**
 * @description Test application without media management (mediaPermissions null).
 */
final class MedialessApp extends AppManifest
{
    /** @description Test id. */
    public function id(): string
    {
        return 'plain';
    }

    /** @description Test tab permission. */
    public function tabPermission(): string
    {
        return 'view-plain';
    }

    /** @description The core log (any log model). */
    public function logModel(): string
    {
        return CoreLog::class;
    }
}
