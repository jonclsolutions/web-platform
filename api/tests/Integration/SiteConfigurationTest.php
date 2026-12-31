<?php

/**
 * @file SiteConfigurationTest.php
 * @path api/tests/Integration/SiteConfigurationTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the site configuration (SiteConfigurationController,
 *   PageTitleController): company details with the translated tagline and the logo (no copyright
 *   line, no footer text - texts of the applications since 2026-11),
 *   social links with icons, page titles (of the applications + public; the administration has
 *   none - its tab title is a text of the admin UI), the public configuration.
 * @dependencies
 * - Tests\TestCase; Storage fake (public disk).
 */

namespace Tests\Integration;

use App\Models\Legal\PageTitle;
use App\Models\Legal\SiteSetting;
use App\Support\Mail\CompanyContactInfo;
use App\Models\Legal\SocialLink;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * @description /api/legal/config/*, /api/{web,shop}/page-titles, /api/public/legal/{config,page-titles}.
 */
class SiteConfigurationTest extends TestCase
{
    /** @var string[] All configuration permissions. */
    private const ALL = ['core-legal-config-view', 'core-legal-config-create', 'core-legal-config-update', 'core-legal-config-delete'];

    /**
     * @description Fake public disk (logos, icons).
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    /**
     * @description A valid company details body.
     * @param array<string, mixed> $overrides Field overrides.
     * @return array<string, mixed>
     */
    private function company(array $overrides = []): array
    {
        return array_merge([
            'company_name' => 'Acme s.r.o.', 'ico' => '12345678', 'dic' => 'CZ12345678', 'register_entry' => 'C 1, Městský soud v Praze',
            'contact_email' => 'info@acme.cz',
            'contact_phone' => '+420 111 222 333', 'address' => 'Praha 1', 'brand_tagline' => 'Base', 'google_analytics_id' => 'G-ABC12345',
        ], $overrides);
    }

    /**
     * @description Creates a page title row (rows are defined by SQL in production).
     * @param string $area web / shop / admin.
     * @param string $key Page key.
     * @param int $sort Sort order.
     * @param array<string, string>|null $titles title_i18n.
     * @return PageTitle
     */
    private function pageTitle(string $area, string $key, int $sort, ?array $titles = null): PageTitle
    {
        $row = new PageTitle();
        $row->forceFill(['area' => $area, 'page_key' => $key, 'route_path' => "/{$key}", 'sort_order' => $sort, 'title_i18n' => $titles])->save();

        return $row;
    }

    /**
     * @description The first save on an empty table creates the row; translated fields come as
     *   arrays or JSON strings, the base columns follow the cz text; only validated fields are
     *   stored (logo_path cannot be injected); changed keys are logged; the list needs permission.
     * @input Empty table: PUT with brand_tagline_i18n JSON string {cz, en}, logo_path '../x'; then
     *        PUT same values (no change); GET config.
     * @output 200 brand_tagline 'Ahoj', logo_path null; log lists the keys;
     *   second log "no field changes"; GET settings + ordered social links; 403 without permission.
     */
    public function test_update_settings(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/legal/config')->assertStatus(403);

        $this->signIn($this->userWith(self::ALL));
        $body = $this->company([
            'brand_tagline_i18n' => json_encode(['cz' => 'Ahoj', 'en' => 'Hello']),
            'google_analytics_id' => 'G-ABC12345', 'logo_path' => '../.env',
        ]);

        $this->putJson('/api/legal/config/settings', $body)->assertOk()
            ->assertJsonPath('data.brand_tagline', 'Ahoj')->assertJsonPath('data.brand_tagline_i18n.en', 'Hello')
            ->assertJsonPath('data.google_analytics_id', 'G-ABC12345')->assertJsonPath('data.logo_path', null);
        $this->assertSame(1, SiteSetting::count());
        $this->assertCoreLog('update', 'Updated company details: ');
        $this->putJson('/api/legal/config/settings', $body)->assertOk();
        $this->assertCoreLog('update', 'no field changes detected');

        SocialLink::create(['name' => 'X', 'url' => 'https://x.com', 'icon_path' => '', 'position' => 2]);
        SocialLink::create(['name' => 'FB', 'url' => 'https://fb.com', 'icon_path' => '', 'position' => 1]);
        $this->getJson('/api/legal/config')->assertOk()->assertJsonPath('data.settings.company_name', 'Acme s.r.o.')->assertJsonPath('data.social_links.*.name', ['FB', 'X']);
    }

    /**
     * @description Translations that are not sent (or not decodable) keep the stored ones;
     *   a new logo replaces the old file; validation incl. column lengths and GA format.
     * @input Stored tagline i18n {cz 'Stary'}; PUT with logo; PUT with new logo + tagline i18n 'not json';
     *        PUT invalid values.
     * @output tagline i18n kept, brand_tagline 'Stary'; first logo deleted, second stored; 422 fields.
     */
    public function test_update_settings_keeps_translations_and_replaces_logo(): void
    {
        $this->signIn($this->userWith(['core-legal-config-update']));
        SiteSetting::create($this->company(['brand_tagline_i18n' => ['cz' => 'Stary']]));

        $first = $this->put('/api/legal/config/settings', $this->company(['logo_file' => $this->fakeImage('logo.png')]), ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.brand_tagline', 'Stary')->json('data.logo_path');
        Storage::disk('public')->assertExists($first);

        $second = $this->put('/api/legal/config/settings', $this->company(['logo_file' => $this->fakeImage('new.png'), 'brand_tagline_i18n' => 'not json']), ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.brand_tagline_i18n.cz', 'Stary')->json('data.logo_path');
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        $this->putJson('/api/legal/config/settings', $this->company(['ico' => '', 'contact_email' => 'x', 'contact_phone' => str_repeat('1', 21), 'brand_tagline_i18n' => ['cz' => str_repeat('a', 256)], 'google_analytics_id' => 'UA-1']))
            ->assertStatus(422)->assertJsonValidationErrors(['ico', 'contact_email', 'contact_phone', 'google_analytics_id']);
        $this->putJson('/api/legal/config/settings', $this->company(['brand_tagline_i18n' => ['cz' => str_repeat('a', 256)]]))
            ->assertStatus(422)->assertJsonValidationErrors(['brand_tagline_i18n']);
    }

    /**
     * @description Entry in the register: required when switched on, public, and the profile says which documents
     *   take data from it.
     * @input PUT without it switched on / switched off / filled in; drafts GDPR [Commercial register entry] [Company ID],
     *   TOS [Company ID] [Hosting provider].
     * @output 422; 200 and null on the public pages; 200 and the entry; needed_by register_entry [GDPR], ico [GDPR, TOS].
     */
    public function test_register_entry(): void
    {
        $this->signIn($this->userWith(['core-legal-config-view', 'core-legal-config-update']));
        $this->putJson('/api/legal/config/settings', $this->company(['hidden_fields' => [], 'register_entry' => '']))
            ->assertStatus(422)->assertJsonValidationErrors(['register_entry']);
        $this->putJson('/api/legal/config/settings', $this->company(['hidden_fields' => ['register_entry']]))->assertOk();
        $this->getJson('/api/public/legal/config')->assertOk()->assertJsonPath('data.settings.register_entry', null);
        $this->putJson('/api/legal/config/settings', $this->company(['hidden_fields' => []]))->assertOk();
        $this->getJson('/api/public/legal/config')->assertOk()->assertJsonPath('data.settings.register_entry', 'C 1, Městský soud v Praze');

        foreach (['gdpr' => '[Commercial register entry] [Company ID]', 'tos' => '[Company ID] [Hosting provider]'] as $slug => $content) {
            $type = \App\Models\Legal\DocumentType::firstOrCreate(['slug' => $slug], ['title' => strtoupper($slug)]);
            \App\Models\Legal\DocumentSection::where('document_type_id', $type->id)->delete();
            \App\Models\Legal\DocumentSection::create(['document_type_id' => $type->id, 'position' => 1, 'heading' => 'H', 'content' => $content, 'lang' => 'cz']);
        }
        $this->getJson('/api/legal/config')->assertOk()
            ->assertJsonPath('data.needed_by.register_entry', ['GDPR'])->assertJsonPath('data.needed_by.ico', ['GDPR', 'TOS']);
    }

    /**
     * @description Optional company details (hidden_fields): a switched-off field is not validated
     *   and keeps its stored value, a switched-on one is required (i18n: a text in any language);
     *   hidden_fields comes as an array or a JSON string (multipart), unknown keys are refused,
     *   not sending it keeps the stored choice; the public config and the mail contact info get
     *   switched-off fields as null.
     * @input Stored full row; PUT with dic/phone/GA/tagline switched off and empty / invalid values;
     *        PUT without hidden_fields and without dic; PUT hidden_fields JSON string; invalid keys;
     *        switched-on empty fields; GET public config; CompanyContactInfo::get().
     * @output 200, dic/phone/GA/tagline values kept, hidden_fields stored; 200 with the stored choice;
     *   422 hidden_fields; 422 dic, address, brand_tagline; public dic/phone/GA/tagline(+i18n) null,
     *   no hidden_fields key; contactPhone null.
     */
    public function test_optional_fields(): void
    {
        $this->signIn($this->userWith(['core-legal-config-view', 'core-legal-config-update']));
        SiteSetting::create($this->company(['brand_tagline_i18n' => ['cz' => 'Ahoj']]));
        $hidden = ['dic', 'contact_phone', 'google_analytics_id', 'brand_tagline'];

        $this->putJson('/api/legal/config/settings', $this->company([
            'hidden_fields' => $hidden, 'dic' => '', 'contact_phone' => str_repeat('9', 40), 'google_analytics_id' => 'UA-1',
            'brand_tagline_i18n' => ['cz' => ''],
        ]))->assertOk()->assertJsonPath('data.hidden_fields', $hidden);
        $row = SiteSetting::first();
        $this->assertSame(['CZ12345678', '+420 111 222 333', 'G-ABC12345', ['cz' => 'Ahoj']], [$row->dic, $row->contact_phone, $row->google_analytics_id, $row->brand_tagline_i18n]);

        // Not sent = stored choice stays (dic still switched off, so an empty dic is fine).
        $this->putJson('/api/legal/config/settings', array_merge($this->company(), ['dic' => null]))->assertOk()->assertJsonPath('data.hidden_fields', $hidden);
        $this->putJson('/api/legal/config/settings', $this->company(['hidden_fields' => json_encode(['dic'])]))->assertOk()->assertJsonPath('data.hidden_fields', ['dic']);

        $this->putJson('/api/legal/config/settings', $this->company(['hidden_fields' => ['company_name']]))->assertStatus(422)->assertJsonValidationErrors(['hidden_fields']);
        $this->putJson('/api/legal/config/settings', $this->company(['hidden_fields' => 'not json']))->assertStatus(422)->assertJsonValidationErrors(['hidden_fields']);
        $this->putJson('/api/legal/config/settings', $this->company(['hidden_fields' => [], 'dic' => '', 'address' => '']))->assertStatus(422)->assertJsonValidationErrors(['dic', 'address']);
        $this->putJson('/api/legal/config/settings', $this->company(['hidden_fields' => [], 'brand_tagline' => '', 'brand_tagline_i18n' => ['cz' => ' ', 'en' => '']]))
            ->assertStatus(422)->assertJsonValidationErrors(['brand_tagline']);

        SiteSetting::first()->update(['hidden_fields' => $hidden]);
        $public = $this->getJson('/api/public/legal/config')->assertOk()->json('data.settings');
        foreach (['dic', 'contact_phone', 'google_analytics_id', 'brand_tagline', 'brand_tagline_i18n'] as $column) {
            $this->assertNull($public[$column], $column);
        }
        $this->assertSame(['12345678', 'Praha 1'], [$public['ico'], $public['address']]);
        $this->assertArrayNotHasKey('hidden_fields', $public);
        $this->assertNull(CompanyContactInfo::get()['contactPhone']);
        $this->getJson('/api/legal/config')->assertJsonPath('data.settings.dic', 'CZ12345678');
    }

    /**
     * @description Public configuration: the tagline of the requested language only - a missing
     *   one is null (the page shows 'Cannot load text', never another language) with its map still
     *   sent; switched off it is null with a null map; a list as `lang` is a 422; no copyright /
     *   footer text (texts of the applications); empty configuration.
     * @input No row: GET; row with tagline {cz, en}: ?lang=en, ?lang=de, ?lang[]=x; tagline off.
     * @output settings null, the zone of the installation Europe/Prague (issue #86); en 'Hello'; de null with the map; lang[] 422 (a list in the query,
     *   RejectArrayQuery); no copyright_text /
     *   footer_text keys; switched off null / null.
     */
    public function test_public_config(): void
    {
        $this->getJson('/api/public/legal/config')->assertOk()->assertJsonPath('data.settings', null)->assertJsonPath('data.social_links', [])
            ->assertJsonPath('data.timezone', 'Europe/Prague');

        $row = SiteSetting::create($this->company(['brand_tagline_i18n' => ['cz' => 'Ahoj', 'en' => 'Hello']]));
        $en = $this->getJson('/api/public/legal/config?lang=en')->assertJsonPath('data.settings.brand_tagline', 'Hello')->json('data.settings');
        foreach (['copyright_text', 'copyright_text_i18n', 'footer_text', 'footer_text_i18n'] as $gone) {
            $this->assertArrayNotHasKey($gone, $en, $gone);
        }
        $this->getJson('/api/public/legal/config?lang=de')->assertJsonPath('data.settings.brand_tagline', null)
            ->assertJsonPath('data.settings.brand_tagline_i18n.cz', 'Ahoj');
        $this->getJson('/api/public/legal/config?lang[]=x')->assertStatus(422);

        $row->update(['hidden_fields' => ['brand_tagline']]);
        $this->getJson('/api/public/legal/config?lang=en')->assertJsonPath('data.settings.brand_tagline', null)
            ->assertJsonPath('data.settings.brand_tagline_i18n', null);
    }

    /**
     * @description Two names: the registered name (required) and the company name customers know
     *   (optional). The company name is stored, sent to the public pages and can be emptied; an
     *   older client that does not send it keeps the stored one; longer than 255 is a 422.
     * @input PUT with brand_name 'Acme'; public GET; PUT without brand_name; PUT brand_name '';
     *   PUT 256 characters; PUT without company_name.
     * @output data.brand_name 'Acme', public settings.brand_name 'Acme' + company_name 'Acme s.r.o.';
     *   kept 'Acme'; null; 422 brand_name; 422 company_name.
     */
    public function test_company_name_beside_the_registered_name(): void
    {
        $this->signIn($this->userWith(self::ALL));

        $this->putJson('/api/legal/config/settings', $this->company(['brand_name' => 'Acme']))->assertOk()
            ->assertJsonPath('data.brand_name', 'Acme')->assertJsonPath('data.company_name', 'Acme s.r.o.');
        $this->getJson('/api/public/legal/config')->assertJsonPath('data.settings.brand_name', 'Acme')
            ->assertJsonPath('data.settings.company_name', 'Acme s.r.o.');

        $this->putJson('/api/legal/config/settings', $this->company())->assertOk()->assertJsonPath('data.brand_name', 'Acme');
        $this->putJson('/api/legal/config/settings', $this->company(['brand_name' => '']))->assertOk()->assertJsonPath('data.brand_name', null);
        $this->assertSame('Acme s.r.o.', SiteSetting::first()->displayName());

        $this->putJson('/api/legal/config/settings', $this->company(['brand_name' => str_repeat('a', 256)]))
            ->assertStatus(422)->assertJsonValidationErrors(['brand_name']);
        $this->putJson('/api/legal/config/settings', $this->company(['company_name' => '']))
            ->assertStatus(422)->assertJsonValidationErrors(['company_name']);
    }

    /**
     * @description The company details hold nothing of a single application: a copyright line or
     *   a footer text sent by an older client is ignored and cannot be switched off any more.
     * @input PUT with copyright_text(_i18n) / footer_text(_i18n); hidden_fields ['footer_text'].
     * @output 200 without those keys in the answer; 422 hidden_fields.
     */
    public function test_application_texts_are_not_company_details(): void
    {
        $this->signIn($this->userWith(['core-legal-config-update']));
        SiteSetting::create($this->company());

        $data = $this->putJson('/api/legal/config/settings', $this->company(['copyright_text' => '© X', 'copyright_text_i18n' => ['cz' => '© X'],
            'footer_text' => 'F', 'footer_text_i18n' => ['cz' => 'F']]))->assertOk()->json('data');
        foreach (['copyright_text', 'copyright_text_i18n', 'footer_text', 'footer_text_i18n'] as $gone) {
            $this->assertArrayNotHasKey($gone, $data, $gone);
        }
        $this->putJson('/api/legal/config/settings', $this->company(['hidden_fields' => ['footer_text']]))
            ->assertStatus(422)->assertJsonValidationErrors(['hidden_fields']);
    }

    /**
     * @description Social links: create (with / without icon), edit (icon replaced, position kept
     *   when not sent), delete (icon removed), validation (https URL, column lengths), 404s.
     * @input POST with icon; POST without; PUT (multipart POST route) with a new icon; PUT JSON;
     *        DELETE; invalid bodies; /999.
     * @output 201 icon stored / ''; old icon deleted; position kept; 204 + file gone; 422; 404.
     */
    public function test_social_links(): void
    {
        $this->signIn($this->userWith(self::ALL));

        $link = $this->post('/api/legal/config/social', ['name' => 'Facebook', 'url' => 'https://fb.com/acme', 'position' => 3, 'icon_file' => $this->fakeImage('fb.png')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.name', 'Facebook')->json('data');
        Storage::disk('public')->assertExists($link['icon_path']);
        $this->assertCoreLog('create', 'Added social network: Facebook');
        $this->postJson('/api/legal/config/social', ['name' => 'X', 'url' => 'https://x.com'])->assertCreated()->assertJsonPath('data.icon_path', '')->assertJsonPath('data.position', 0);

        $updated = $this->post("/api/legal/config/social/{$link['id']}", ['name' => 'FB', 'url' => 'https://fb.com', 'icon_file' => $this->fakeImage('fb2.png')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.position', 3)->json('data.icon_path');
        Storage::disk('public')->assertMissing($link['icon_path']);
        Storage::disk('public')->assertExists($updated);
        $this->putJson("/api/legal/config/social/{$link['id']}", ['name' => 'FB', 'url' => 'https://fb.com', 'position' => 1])->assertOk()->assertJsonPath('data.icon_path', $updated)->assertJsonPath('data.position', 1);
        $this->assertCoreLog('update', 'Updated social network: FB');

        $this->postJson('/api/legal/config/social', ['name' => str_repeat('n', 51), 'url' => 'javascript:alert(1)'])->assertStatus(422)->assertJsonValidationErrors(['name', 'url']);
        $this->postJson('/api/legal/config/social', ['name' => 'Long', 'url' => 'https://x.com/' . str_repeat('a', 250)])->assertStatus(422)->assertJsonValidationErrors(['url']);
        $this->putJson('/api/legal/config/social/999', ['name' => 'X', 'url' => 'https://x.com'])->assertStatus(404);

        $this->deleteJson("/api/legal/config/social/{$link['id']}")->assertNoContent();
        Storage::disk('public')->assertMissing($updated);
        $this->assertCoreLog('delete', 'Deleted social network: FB');
        $plain = SocialLink::where('name', 'X')->sole();
        $this->deleteJson("/api/legal/config/social/{$plain->id}")->assertNoContent();
        $this->deleteJson('/api/legal/config/social/999')->assertStatus(404);
    }

    /**
     * @description Page titles are managed per module, each area on its own endpoint with the
     *   permissions of its module (web/edit-website, shop/edit-eshop, core/settings): a list
     *   contains only its area (sort order); an update merges the sent languages, strips HTML,
     *   collapses whitespace (max 120 chars), ignores invalid language keys, logs only changed
     *   rows into the module's log and refuses ids of another area or stale ids; the public map
     *   leaves out empty translations.
     * @input shop.cart (1), web.home (2) {cz, en Home}, web.about (1); accounts without
     *   permission, web editor, shop editor, core config editor.
     * @output 403 without permission and for other modules; web [about, home], shop [cart]; no
     *   endpoint of the administration any more (404 / 405 for the core config editor); home
     *   cz '<b>…</b>  x' → '… x', en kept, de without <i>, fr (not a web language)
     *   and a stored title of a deleted language (sk) dropped; 1 web_logs row; cart id
     *   on the web endpoint / id 999 → 422; shop_logs rows; public map.
     */
    public function test_page_titles(): void
    {
        // Languages of the modules: web cz, en, de; shop cz (titles are stored only in them).
        $storage = sys_get_temp_dir() . '/jsw-page-titles-' . uniqid();
        \Illuminate\Support\Facades\File::makeDirectory($storage . '/app/public/translations', 0755, true);
        \Illuminate\Support\Facades\File::put($storage . '/app/public/translations/languages.json', json_encode([
            ['code' => 'cz', 'module' => 'web', 'active' => true, 'isBuiltIn' => true],
            ['code' => 'en', 'module' => 'web', 'active' => true],
            ['code' => 'de', 'module' => 'web', 'active' => false],
            ['code' => 'cz', 'module' => 'shop', 'active' => true, 'isBuiltIn' => true],
        ]));
        $this->app->useStoragePath($storage);
        $this->beforeApplicationDestroyed(fn () => \Illuminate\Support\Facades\File::deleteDirectory($storage));

        $cart = $this->pageTitle('shop', 'cart', 1, ['cz' => '', 'en' => null]);
        $home = $this->pageTitle('web', 'home', 2, ['cz' => 'Domů', 'en' => 'Home', 'sk' => 'Domov']);
        $about = $this->pageTitle('web', 'about', 1);

        $this->signIn($this->user());
        foreach (['/api/web/page-titles', '/api/shop/page-titles'] as $url) {
            $this->getJson($url)->assertStatus(403);
        }

        // Web module: only web pages, nothing of the other modules.
        $this->signIn($this->userWith(['web-edit-website-view', 'web-edit-website-update']));
        $this->getJson('/api/web/page-titles')->assertOk()->assertJsonPath('data.*.id', [$about->id, $home->id]);
        $this->getJson('/api/shop/page-titles')->assertStatus(403);

        $this->putJson('/api/web/page-titles', ['titles' => [
            ['id' => $home->id, 'title_i18n' => ['CZ' => "<b>Úvod</b>\n  x", 'de' => '<i>' . str_repeat('d', 110) . '</i>', 'bad key!' => 'x', 'fr' => 'Accueil']],
            ['id' => $about->id, 'title_i18n' => []],
        ]])->assertOk()->assertJsonPath('data.*.id', [$about->id, $home->id]);

        $titles = $home->fresh()->title_i18n;
        $this->assertSame(['Úvod x', 'Home', str_repeat('d', 110)], [$titles['cz'], $titles['en'], $titles['de']]);
        $this->assertArrayNotHasKey('bad key!', $titles);
        $this->assertSame(['cz', 'en', 'de'], array_keys($titles));
        $this->assertSame(1, \App\Apps\Web\Models\WebLog::where('event_type', 'update')->where('description', 'Updated page title: web.home')->count());

        $this->putJson('/api/web/page-titles', ['titles' => [['id' => $cart->id, 'title_i18n' => ['cz' => 'Hack']]]])->assertStatus(422)
            ->assertJson(['message' => 'Some pages do not exist anymore. Reload the page.']);
        $this->assertSame('', $cart->fresh()->title_i18n['cz']);
        $this->putJson('/api/web/page-titles', ['titles' => [['id' => 999, 'title_i18n' => []]]])->assertStatus(422);
        $this->putJson('/api/web/page-titles', ['titles' => [['id' => $home->id, 'title_i18n' => 'x']]])->assertStatus(422);
        $this->putJson('/api/web/page-titles', [])->assertStatus(422)->assertJsonValidationErrors(['titles']);

        // E-shop module.
        $this->signIn($this->userWith(['shop-edit-eshop-view', 'shop-edit-eshop-update']));
        $this->getJson('/api/shop/page-titles')->assertOk()->assertJsonPath('data.*.id', [$cart->id]);
        $this->putJson('/api/shop/page-titles', ['titles' => [['id' => $cart->id, 'title_i18n' => ['cz' => 'Košík']]]])->assertOk();
        $this->assertTrue(\App\Apps\Shop\Models\ShopLog::where('description', 'Updated page title: shop.cart')->exists());
        $this->getJson('/api/web/page-titles')->assertStatus(403);

        // Administration: no editable titles (the tab title is a text of the admin UI).
        $this->signIn($this->userWith(['core-legal-config-view', 'core-legal-config-update']));
        $this->getJson('/api/legal/config/page-titles')->assertNotFound();
        // (the fallback route answers GET only - another method is 405)
        $this->putJson('/api/legal/config/page-titles', ['titles' => [['id' => $home->id, 'title_i18n' => ['cz' => 'x']]]])->assertStatus(405);

        $this->app['auth']->forgetGuards();
        $public = $this->getJson('/api/public/legal/page-titles')->assertOk()->json('data');
        $this->assertSame(['cz' => 'Úvod x', 'en' => 'Home', 'de' => str_repeat('d', 110)], $public['web.home']);
        $this->assertSame(['cz' => 'Košík'], $public['shop.cart']);
        $this->assertSame([], $public['web.about']);
    }

    /**
     * @description A page whose title row is not in the database yet (a new application before its
     *   base data is seeded) gets the default title of its application; a stored row wins over the
     *   default. The application is any registered one (the core depends on none).
     * @input Empty legal_page_titles; first default title of the registered seeders; then that
     *   row stored with its own Czech title.
     * @output Default title_i18n (filled texts); then only the stored title.
     */
    public function test_public_titles_fall_back_to_the_defaults_of_the_applications(): void
    {
        DB::table('legal_page_titles')->delete();
        $default = collect(\App\Support\Apps\AppRegistry::baseDataSeeders())
            ->flatMap(fn (string $seeder) => $seeder::pageTitles())->first();
        if ($default === null) {
            $this->markTestSkipped('No registered application has page titles.');
        }
        $key = "{$default['area']}.{$default['page_key']}";
        $filled = array_filter($default['title_i18n'], fn ($value) => is_string($value) && $value !== '');

        $this->assertSame($filled, $this->getJson('/api/public/legal/page-titles')->assertOk()->json('data')[$key] ?? null);

        DB::table('legal_page_titles')->insert(['area' => $default['area'], 'page_key' => $default['page_key'],
            'route_path' => $default['route_path'], 'title_i18n' => json_encode(['cz' => 'Vlastní']), 'sort_order' => 1, 'updated_at' => now()]);
        $this->assertSame(['cz' => 'Vlastní'], $this->getJson('/api/public/legal/page-titles')->assertOk()->json('data')[$key] ?? null);
    }
}
