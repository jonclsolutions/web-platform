<?php
/**
 * @file BookingSeoTest.php
 * @path api/tests/Apps/Booking/Feature/BookingSeoTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The public reservation pages for search engines: the sitemap lists the list of the
 *   events, the privacy policy of the reservation layout and the events of the public list in every
 *   language the reservations offer (hreflang); never a link-only or archived event, never anything
 *   while the reservations are in maintenance; robots.txt keeps the secret links (event link,
 *   cancel link) out of the search engines.
 * @dependencies BookingFixtures; a temporary storage with languages.json of the module (cz + en
 *   switched on, de switched off).
 */

namespace Tests\Apps\Booking\Feature;

use App\Apps\Booking\BookingApp;
use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\Apps\Booking\Support\BookingFixtures;
use Tests\TestCase;

class BookingSeoTest extends TestCase
{
    use BookingFixtures;

    /**
     * @description Own storage: the reservations offer cz and en (on) and de (off); the address of
     *   the site https://example.com.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $storage = sys_get_temp_dir() . '/rpsw-booking-seo-' . uniqid();
        $dir = $storage . '/app/public/translations';
        File::makeDirectory($dir . '/booking', 0755, true);
        File::put($dir . '/languages.json', json_encode([
            ['code' => 'cz', 'module' => 'booking', 'active' => true, 'isBuiltIn' => true],
            ['code' => 'en', 'module' => 'booking', 'active' => true],
            ['code' => 'de', 'module' => 'booking', 'active' => false],
        ]));
        $this->app->useStoragePath($storage);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($storage));
        Cache::forget(BookingSetting::ACTIVE_CACHE_KEY);
        config(['app.frontend_url' => 'https://example.com']);
    }

    /**
     * @description The paths of the application: the list, the privacy policy and the events of the
     *   public list sorted by the slug.
     * @input Events: public active `konzultace`, public paused `kurz`, link-only `tajna`, public
     *   archived `stara`.
     * @output ['/booking', '/booking/privacy-policy', '/booking/konzultace', '/booking/kurz'].
     */
    public function test_sitemap_paths(): void
    {
        $this->event(['slug' => 'kurz', 'status' => BookingEvent::STATUS_PAUSED]);
        $this->event(['slug' => 'konzultace']);
        $this->event(['slug' => 'tajna', 'visibility' => BookingEvent::VISIBILITY_LINK]);
        $this->event(['slug' => 'stara', 'status' => BookingEvent::STATUS_ARCHIVED]);

        $this->assertSame(['/booking', '/booking/privacy-policy', '/booking/konzultace', '/booking/kurz'], (new BookingApp())->sitemapPaths());
    }

    /**
     * @description The sitemap of the site: the reservation pages in cs and en (not the inactive
     *   de) with hreflang alternates; no secret link, no cancel page.
     * @input Public event `konzultace`, link-only event `tajna`; reservations on.
     * @output loc /cs/booking, /en/booking, /cs/booking/konzultace, /en/booking/privacy-policy;
     *   hreflang cs / en / x-default of the event; no /de/booking, tajna, /link/, /cancel/.
     */
    public function test_sitemap_lists_the_reservation_pages(): void
    {
        BookingSetting::current();
        $this->event(['slug' => 'konzultace']);
        $this->event(['slug' => 'tajna', 'visibility' => BookingEvent::VISIBILITY_LINK]);

        $xml = simplexml_load_string($this->get('/sitemap.xml')->assertOk()->getContent());
        $this->assertNotFalse($xml);
        $xml->registerXPathNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $xml->registerXPathNamespace('x', 'http://www.w3.org/1999/xhtml');
        $locs = array_map('strval', $xml->xpath('//s:url/s:loc'));
        foreach (['https://example.com/cs/booking', 'https://example.com/en/booking', 'https://example.com/cs/booking/konzultace',
            'https://example.com/en/booking/privacy-policy'] as $expected) {
            $this->assertContains($expected, $locs);
        }
        foreach ($locs as $loc) {
            $this->assertDoesNotMatchRegularExpression('#/de/booking|tajna|/booking/link/|/booking/cancel/#', $loc);
        }

        $alternates = [];
        foreach ($xml->xpath("//s:url[s:loc='https://example.com/cs/booking/konzultace']/x:link") as $link) {
            $alternates[(string) $link['hreflang']] = (string) $link['href'];
        }
        $this->assertSame(['cs' => 'https://example.com/cs/booking/konzultace', 'en' => 'https://example.com/en/booking/konzultace',
            'x-default' => 'https://example.com/en/booking/konzultace'], $alternates);
    }

    /**
     * @description Reservations in maintenance: no reservation page in the sitemap.
     * @input BookingSetting is_booking_active false; a public event.
     * @output No /booking address in the sitemap.
     */
    public function test_sitemap_skips_the_reservations_in_maintenance(): void
    {
        BookingSetting::current()->update(['is_booking_active' => false]);
        $this->event(['slug' => 'konzultace']);

        $this->assertStringNotContainsString('/booking', $this->get('/sitemap.xml')->assertOk()->getContent());
    }

    /**
     * @description robots.txt disallows the secret link of an event and the cancel link in every
     *   language (BookingApp::robotsDisallowed(), each line once).
     * @input GET /robots.txt.
     * @output Lines 'Disallow: /*\/booking/link/' and 'Disallow: /*\/booking/cancel/' once each.
     */
    public function test_robots_hides_the_secret_links(): void
    {
        $this->assertSame(['/*/booking/link/', '/*/booking/cancel/'], (new BookingApp())->robotsDisallowed());
        $text = $this->get('/robots.txt')->assertOk()->getContent();
        $this->assertSame(1, substr_count($text, "Disallow: /*/booking/link/\n"));
        $this->assertStringContainsString("Disallow: /*/booking/link/\n", $text);
        $this->assertStringContainsString("Disallow: /*/booking/cancel/\n", $text);
    }
}
