<?php
/**
 * @file MediaSafetyTest.php
 * @path api/tests/Feature/Core/MediaSafetyTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Safe processing of the uploaded media (audit 2026-12-01): phone photos stored
 *   upright, animated / oversized images refused with their error code before decoding, the
 *   metadata of MP4 / WebM videos removed without breaking the file, a new video drops the old
 *   poster, error codes of the 422 answers, no file left behind by a failed store, a parallel
 *   first upload of a slot becomes an update.
 * @dependencies MediaStore, MediaImage, MediaVideo, MediaFileException, CoreMedia, fake public disk,
 *   the test application MediaGalleryApp (its slots - no installed application needed).
 */

namespace Tests\Feature\Core;

use App\Models\Core\CoreMedia;
use App\Support\Media\MediaStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\Media\MediaGalleryApp;
use Tests\TestCase;

class MediaSafetyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        MediaGalleryApp::register();
        $this->signIn($this->userWith([MediaGalleryApp::UPDATE]));
    }

    /**
     * @description A JPEG of a phone held upright (EXIF orientation 6, pixels stored landscape) is
     *   stored upright; the EXIF block itself is not in the stored WebP.
     * @input JPEG 80×40 with orientation 6 into home.story_1.
     * @output 200; stored 40×80 (portrait); no "Exif" in the file.
     */
    public function test_phone_photo_is_stored_upright(): void
    {
        $response = $this->upload('home.story_1', $this->file('photo.jpg', $this->jpegWithOrientation(80, 40, 6)))->assertOk();
        $binary = Storage::disk('public')->get($response->json('data.media.path'));
        $image = imagecreatefromstring($binary);

        $this->assertSame([40, 80], [imagesx($image), imagesy($image)]);
        $this->assertStringNotContainsString('Exif', $binary);
    }

    /**
     * @description Animated images and images too large to process are refused with their code
     *   BEFORE decoding (no fatal error): animated WebP, APNG, over 12000 px per side, over 40 Mpx,
     *   more pixels than the free memory of PHP allows (with the raise switched off).
     * @input each file into services.main; the memory case with memory_limit just above the usage
     *   and media.process_memory_mb 0.
     * @output 422 MEDIA_IMAGE_ANIMATED ×2, MEDIA_IMAGE_TOO_LARGE ×3; nothing stored.
     */
    public function test_animated_and_oversized_images_are_refused(): void
    {
        $this->upload('services.main', $this->file('a.webp', $this->animatedWebp()))->assertStatus(422)->assertJsonPath('error_code', 'MEDIA_IMAGE_ANIMATED');
        $this->upload('services.main', $this->file('a.png', $this->apng()))->assertJsonPath('error_code', 'MEDIA_IMAGE_ANIMATED');
        $this->upload('services.main', $this->file('wide.png', $this->pngBinary(12001, 2)))->assertJsonPath('error_code', 'MEDIA_IMAGE_TOO_LARGE');
        $this->upload('services.main', $this->file('big.png', $this->pngBinary(8000, 5001)))->assertJsonPath('error_code', 'MEDIA_IMAGE_TOO_LARGE');

        $limit = ini_get('memory_limit');
        config(['media.process_memory_mb' => 0]);
        $png = $this->file('photo.png', $this->pngBinary(2000, 1500));
        ini_set('memory_limit', (string) (memory_get_usage(true) + 24 * 1024 * 1024));
        try {
            $this->upload('services.main', $png)->assertJsonPath('error_code', 'MEDIA_IMAGE_TOO_LARGE');
        } finally {
            ini_set('memory_limit', $limit);
        }
        $this->assertSame(0, CoreMedia::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    /**
     * @description The metadata of an MP4 (GPS of a phone in udta/©xyz, a meta box in a track,
     *   XMP in a top-level uuid box, recording times) is removed in place: the size and the media
     *   data stay identical, the file is still an MP4.
     * @input MP4 with all of the above into home.demo_video.
     * @output 200; same size; no GPS / XMP text; udta/meta/uuid gone (free boxes); mvhd times 0;
     *   mdat unchanged; detected as video/mp4.
     */
    public function test_mp4_metadata_is_removed(): void
    {
        $original = $this->mp4WithMetadata();
        $path = $this->upload('home.demo_video', $this->file('v.mp4', $original))->assertOk()->json('data.media.path');
        $stored = Storage::disk('public')->get($path);

        $this->assertSame(strlen($original), strlen($stored));
        foreach (['+50.0755+014.4378/', 'udta', 'uuid', 'meta', 'Pixel 8', 'xmp:CreateDate'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored, $secret);
        }
        $mvhd = strpos($stored, 'mvhd');
        $this->assertSame(str_repeat("\0", 8), substr($stored, $mvhd + 8, 8));
        $this->assertSame(substr($original, strpos($original, 'mdat')), substr($stored, strpos($stored, 'mdat')));
        $this->assertSame('video/mp4', (new \finfo(FILEINFO_MIME_TYPE))->buffer($stored));
    }

    /**
     * @description The metadata of a WebM (Tags, the Title and DateUTC of Info) becomes Void
     *   elements of the same length; the cluster stays.
     * @input WebM with a title, a date and a GPS tag into home.demo_video.
     * @output 200; same size; no title / GPS text; the cluster bytes unchanged; video/webm.
     */
    public function test_webm_metadata_is_removed(): void
    {
        $original = $this->webmWithMetadata();
        $path = $this->upload('home.demo_video', $this->file('v.webm', $original))->assertOk()->json('data.media.path');
        $stored = Storage::disk('public')->get($path);

        $this->assertStringEndsWith('.webm', $path);
        $this->assertSame(strlen($original), strlen($stored));
        $this->assertStringNotContainsString('Holiday at home', $stored);
        $this->assertStringNotContainsString('+50.0755', $stored);
        $this->assertStringEndsWith('CLUSTERDATA', $stored);
        $this->assertSame('video/webm', (new \finfo(FILEINFO_MIME_TYPE))->buffer($stored));
    }

    /**
     * @description A video whose structure cannot be walked is refused (never stored with its
     *   metadata); a poster without a video and an upload that did not arrive whole get their codes.
     * @input MP4 of a bare ftyp box; poster alone on an empty slot; a file with UPLOAD_ERR_INI_SIZE.
     * @output 422 MEDIA_VIDEO_UNREADABLE, MEDIA_NO_VIDEO (field poster), MEDIA_UPLOAD_FAILED; nothing stored.
     */
    public function test_unreadable_video_and_other_codes(): void
    {
        $bare = pack('N', 24) . 'ftypisom' . pack('N', 512) . 'isomiso2' . str_repeat("\0", 64);
        $this->upload('home.demo_video', $this->file('v.mp4', $bare))->assertStatus(422)->assertJsonPath('error_code', 'MEDIA_VIDEO_UNREADABLE');
        $this->post('/api/media/gallery/home.demo_video', ['poster' => $this->file('p.png', $this->pngBinary(40, 20))], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error_code', 'MEDIA_NO_VIDEO')->assertJsonPath('field', 'poster');
        $path = tempnam(sys_get_temp_dir(), 'media');
        file_put_contents($path, $this->pngBinary(40, 20));
        $this->upload('home.hero', new UploadedFile($path, 'x.png', 'image/png', UPLOAD_ERR_INI_SIZE, true))
            ->assertStatus(422)->assertJsonPath('error_code', 'MEDIA_UPLOAD_FAILED');

        $this->assertSame(0, CoreMedia::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    /**
     * @description A new video without a poster drops the poster of the previous video (it showed
     *   a frame of another video) and its file; a new poster alone keeps the video.
     * @input video + poster; new video alone; new poster alone.
     * @output poster null and the old poster file deleted; then a poster with the same video path.
     */
    public function test_new_video_drops_the_old_poster(): void
    {
        $first = $this->post('/api/media/gallery/home.demo_video', ['file' => $this->file('v.mp4', $this->mp4WithMetadata()), 'poster' => $this->file('p.png', $this->pngBinary(40, 20))],
            ['Accept' => 'application/json'])->assertOk()->json('data.media');
        $second = $this->upload('home.demo_video', $this->file('w.mp4', $this->mp4WithMetadata()))->assertOk()->json('data.media');

        $this->assertNull($second['poster_path']);
        Storage::disk('public')->assertMissing($first['poster_path']);
        Storage::disk('public')->assertMissing($first['path']);

        $third = $this->post('/api/media/gallery/home.demo_video', ['poster' => $this->file('p.png', $this->pngBinary(40, 20))], ['Accept' => 'application/json'])->assertOk()->json('data.media');
        $this->assertSame($second['path'], $third['path']);
        $this->assertNotNull($third['poster_path']);
    }

    /**
     * @description A store whose row cannot be written deletes the files it wrote (no public file
     *   without its row); a parallel first upload that created the row in the meantime turns the
     *   second store into an update of that row.
     * @input saving listener throwing; then a creating listener inserting the same slot first.
     * @output exception and an empty disk; then one row for the slot with the new file.
     */
    public function test_failed_store_leaves_no_file_and_race_becomes_update(): void
    {
        $slot = MediaStore::slots('gallery')['home.story_1'];
        CoreMedia::saving(function () {
            throw new RuntimeException('database down');
        });
        try {
            MediaStore::storeImage('gallery', $slot, $this->file('p.png', $this->pngBinary(60, 80)), null);
            $this->fail('The store should have failed.');
        } catch (RuntimeException $e) {
            $this->assertSame('database down', $e->getMessage());
        }
        $this->assertSame([], Storage::disk('public')->allFiles());
        CoreMedia::flushEventListeners();

        $raced = false;
        CoreMedia::creating(function () use (&$raced) {
            if (!$raced) {
                $raced = true;
                DB::table('core_media')->insert(['module' => 'gallery', 'slot_key' => 'home.story_1', 'type' => 'image', 'path' => 'media/gallery/other.webp',
                    'width' => 1, 'height' => 1, 'size_bytes' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
        $media = MediaStore::storeImage('gallery', $slot, $this->file('p.png', $this->pngBinary(60, 80)), null);
        CoreMedia::flushEventListeners();

        $this->assertSame(1, CoreMedia::where('slot_key', 'home.story_1')->count());
        $this->assertSame($media->path, CoreMedia::where('slot_key', 'home.story_1')->value('path'));
        Storage::disk('public')->assertExists($media->path);
    }

    /**
     * @description A large image (an 8K wallpaper, 33 Mpx) is processed: the memory limit of the
     *   request is raised for it (to media.process_memory_mb) instead of a refusal.
     * @input memory_limit 200 MB over the memory of this process (all tests run in one, its usage grows with their
     *   number), process_memory_mb 460 MB over it; PNG 7680 × 4320 into home.hero.
     * @output 200; the widths 800 / 1600 / 2400 stored; memory_limit = process_memory_mb afterwards.
     */
    public function test_a_large_wallpaper_raises_the_memory_of_its_request(): void
    {
        $limit = ini_get('memory_limit');
        $png = $this->file('wallpaper.png', $this->pngBinary(7680, 4320));
        $used = intdiv(memory_get_usage(true), 1024 ** 2);
        ini_set('memory_limit', ($used + 200) . 'M');
        config(['media.process_memory_mb' => $used + 460]);
        try {
            $media = $this->upload('home.hero', $png)->assertOk()->json('data.media');
            $this->assertSame([800, 1600, 2400], array_column($media['variants'], 'width'));
            $this->assertSame((string) (($used + 460) * 1024 ** 2), ini_get('memory_limit'));
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param string $slot Slot key.
     * @param UploadedFile $file Upload as `file`.
     * @return \Illuminate\Testing\TestResponse
     */
    private function upload(string $slot, UploadedFile $file)
    {
        return $this->post("/api/media/gallery/{$slot}", ['file' => $file], ['Accept' => 'application/json']);
    }

    /**
     * @description A real upload of a content (its type is read from the content).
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

    /** @return string PNG of a size (one colour). */
    private function pngBinary(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image, null, 9);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    /** @return string JPEG with an EXIF APP1 segment holding only the orientation. */
    private function jpegWithOrientation(int $width, int $height, int $orientation): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        // TIFF (little endian) with one IFD entry: 0x0112 SHORT 1 = orientation
        $tiff = 'II' . pack('v', 42) . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);
        $app1 = "\xFF\xE1" . pack('n', 2 + 6 + strlen($tiff)) . "Exif\0\0" . $tiff;

        return substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2);
    }

    /** @return string WebP header of an animation (VP8X with the animation flag, 100×100 canvas). */
    private function animatedWebp(): string
    {
        $vp8x = 'VP8X' . pack('V', 10) . chr(0x02) . "\0\0\0" . substr(pack('V', 99), 0, 3) . substr(pack('V', 99), 0, 3);
        $anim = 'ANIM' . pack('V', 6) . str_repeat("\0", 6);
        $body = 'WEBP' . $vp8x . $anim;

        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    /** @return string PNG with an acTL chunk before its image data (APNG). */
    private function apng(): string
    {
        $png = $this->pngBinary(20, 20);
        $data = pack('NN', 2, 0);
        $chunk = pack('N', strlen($data)) . 'acTL' . $data . pack('N', crc32('acTL' . $data));

        return substr($png, 0, 33) . $chunk . substr($png, 33);
    }

    /** @return string MP4 with GPS (udta/©xyz), a track meta box, XMP in a top-level uuid box and times. */
    private function mp4WithMetadata(): string
    {
        $box = fn (string $type, string $data) => pack('N', 8 + strlen($data)) . $type . $data;
        $mvhd = $box('mvhd', "\0\0\0\0" . pack('NN', 3_800_000_000, 3_800_000_001) . str_repeat("\1", 88));
        $udta = $box('udta', $box("\xA9xyz", pack('nn', 18, 0) . '+50.0755+014.4378/') . $box("\xA9mod", 'Pixel 8'));
        $trak = $box('trak', $box('tkhd', "\0\0\0\0" . pack('NN', 3_800_000_000, 3_800_000_001) . str_repeat("\1", 72))
            . $box('mdia', $box('mdhd', "\0\0\0\0" . pack('NN', 3_800_000_000, 3_800_000_001) . str_repeat("\1", 12)))
            . $box('meta', "\0\0\0\0" . 'Pixel 8'));
        $xmp = $box('uuid', "\xBE\x7A\xCF\xCB\x97\xA9\x42\xE8\x9C\x71\x99\x94\x91\xE3\xAF\xAC" . '<x:xmpmeta xmp:CreateDate="2026"/>');

        return $box('ftyp', 'isom' . pack('N', 512) . 'isomiso2avc1mp41') . $xmp . $box('moov', $mvhd . $udta . $trak) . $box('mdat', str_repeat("\x42", 256));
    }

    /** @return string WebM with a title, a date and a Tags element before the cluster. */
    private function webmWithMetadata(): string
    {
        $element = fn (string $id, string $data) => $id . chr(0x80 | strlen($data)) . $data;
        $header = $element("\x1A\x45\xDF\xA3", $element("\x42\x86", "\x01") . $element("\x42\x82", 'webm') . $element("\x42\x87", "\x04") . $element("\x42\x85", "\x02"));
        $info = $element("\x15\x49\xA9\x66", $element("\x2A\xD7\xB1", "\x0F\x42\x40") . $element("\x7B\xA9", 'Holiday at home') . $element("\x44\x61", pack('J', 123456789)));
        $tags = $element("\x12\x54\xC3\x67", $element("\x73\x73", $element("\x67\xC8", $element("\x45\xA3", 'LOCATION') . $element("\x44\x87", '+50.0755+014.4378'))));
        $cluster = "\x1F\x43\xB6\x75" . chr(0x80 | 11) . 'CLUSTERDATA';
        $segmentData = $info . $tags . $cluster;

        return $header . "\x18\x53\x80\x67" . "\x01" . substr(pack('J', strlen($segmentData)), 1) . $segmentData;
    }
}
