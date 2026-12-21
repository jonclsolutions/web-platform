<?php

/**
 * @file WebMediaTest.php
 * @path api/tests/Apps/Web/Feature/WebMediaTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the media of the website (WebApp::mediaSlots(), mediaPermissions()
 *   through CoreMediaController): its 9 slots behind the permissions of the Texts of the website,
 *   an upload and a refused change in the web log, the public list. The processing of the media
 *   is tested by the core (MediaTest, MediaSafetyTest).
 * @dependencies Tests\TestCase (InteractsWithAccounts), Storage::fake('public'), GD (test image),
 *   WebApp, WebLog.
 */

namespace Tests\Apps\Web\Feature;

use App\Apps\Web\Models\WebLog;
use App\Apps\Web\WebApp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * @description Media of the website.
 */
class WebMediaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    /**
     * @description The website offers its 23 slots (home.hero first, with its default; about.story on
     *   the page about, with about.service_1-3) to the Texts
     *   of the website: view lists them (cannot change, a try is in the web log), update uploads
     *   (in the web log, in the public list); a guest gets 401.
     * @input Guest; account with web-edit-website-view (GET, POST); account with
     *   web-edit-website-update (POST home.story_1 300×400 PNG); public GET.
     * @output 401; 23 slots in the order of WebApp::MEDIA_SLOTS, can_update false, 403 + update_denied
     *   web log; 200 + upload web log; public data home.story_1.
     */
    public function test_slots_permissions_and_log_of_the_website(): void
    {
        $this->getJson('/api/media/web')->assertUnauthorized();

        $this->signIn($this->userWith(['web-edit-website-view']));
        $index = $this->getJson('/api/media/web')->assertOk()->assertJsonPath('data.can_update', false);
        $this->assertSame(array_keys(WebApp::MEDIA_SLOTS), array_column($index->json('data.slots'), 'key'));
        $this->assertCount(23, $index->json('data.slots'));
        $story = collect($index->json('data.slots'))->firstWhere('key', 'about.story');
        $this->assertSame(['about', 'assets/images/about/about-story.svg'], [$story['page'], $story['default']]);
        $service = collect($index->json('data.slots'))->firstWhere('key', 'about.service_3');
        $this->assertSame(['about', 'assets/images/about/about-service-3.svg'], [$service['page'], $service['default']]);
        $this->assertSame(WebApp::MEDIA_SLOTS['home.hero']['default'], $index->json('data.slots.0.default'));
        $this->post('/api/media/web/home.story_1', ['file' => $this->png(300, 400)], ['Accept' => 'application/json'])->assertForbidden();
        $this->assertTrue(WebLog::where('event_type', 'update_denied')->exists());

        $this->signIn($this->userWith(['web-edit-website-update']));
        $this->post('/api/media/web/home.story_1', ['file' => $this->png(300, 400)])->assertOk();
        $this->assertTrue(WebLog::where('description', "Uploaded the image of the media slot 'home.story_1'")->exists());
        $this->assertArrayHasKey('home.story_1', $this->getJson('/api/public/media/web')->assertOk()->json('data'));
    }

    /**
     * @description A real PNG of a size.
     * @param int $width Width.
     * @param int $height Height.
     * @return UploadedFile
     */
    private function png(int $width, int $height): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        $path = tempnam(sys_get_temp_dir(), 'media') . '.png';
        imagepng($image, $path);
        imagedestroy($image);

        return new UploadedFile($path, 'photo.png', 'image/png', null, true);
    }
}
