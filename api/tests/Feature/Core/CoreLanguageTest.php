<?php

/**
 * @file CoreLanguageTest.php
 * @path api/tests/Feature/Core/CoreLanguageTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the central languages (CoreLanguageController, LanguageCatalog):
 *   the list with where each language is offered, adding / renaming a language and its icon
 *   (raster only, the extension of the content), deleting a language from the whole installation
 *   (every application and the core content; published legal versions kept), the permissions and
 *   the audit log; the catalog reading the former flat file, ignoring modules of removed
 *   applications; and the migration of the file and of the permissions.
 * @dependencies
 * - Tests\TestCase; a temporary storage folder (useStoragePath) + Storage fake (public disk).
 * - Test applications LanguageAlphaApp, LanguageBetaApp (own languages) and LanguageCoreApp
 *   (the central languages) - the core never needs an installed application (module removal).
 */

namespace Tests\Feature\Core;

use App\Models\Core\CoreLog;
use App\Models\Legal\DocumentSection;
use App\Models\Legal\DocumentType;
use App\Models\Legal\DocumentVersion;
use App\Models\Legal\PageTitle;
use App\Models\Legal\SiteSetting;
use App\Support\Apps\AppManifest;
use App\Support\I18n\LanguageCatalog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * @description /api/core/languages.
 */
class CoreLanguageTest extends TestCase
{
    /** @var string Temporary storage folder of the test (languages.json is a real file). */
    private string $storage;

    /** @var string[] Every permission of the page. */
    private const ALL = ['core-languages-view', 'core-languages-create', 'core-languages-update', 'core-languages-delete'];

    /**
     * @description Points storage_path() to an empty temporary folder and fakes the public disk.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . '/core-languages-' . uniqid();
        File::makeDirectory($this->storage . '/app/public/translations', 0755, true);
        $this->app->useStoragePath($this->storage);
        Storage::fake('public');
    }

    /**
     * @description Registers only the test applications (alpha + beta with their own languages,
     *   core-texts following the central languages) and clears their records.
     * @return void
     */
    private function testApps(): void
    {
        config(['apps.apps' => [LanguageAlphaApp::class, LanguageBetaApp::class, LanguageCoreApp::class], 'apps.enabled' => []]);
        LanguageAlphaApp::$deleted = [];
        LanguageCoreApp::$deleted = [];
    }

    /**
     * @description Removes the temporary storage folder.
     * @return void
     */
    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    /**
     * @description Writes languages.json (any shape).
     * @param array $content Decoded content.
     * @return void
     */
    private function store(array $content): void
    {
        File::put(LanguageCatalog::path(), json_encode($content));
    }

    /**
     * @description The stored file.
     * @return array
     */
    private function stored(): array
    {
        return json_decode(File::get(LanguageCatalog::path()), true);
    }

    /**
     * @description The list: every central language with its icon URL and the registered
     *   applications offering it (switched on or not); a module of a removed application is not
     *   listed; needs core-languages-view.
     * @input test applications alpha + beta; catalog cz, en, de (icon); alpha [cz, en on], beta
     *   [cz, de off], blog [en on] (no such application); GET core/languages; without the permission.
     * @output cz in alpha + beta on; en in alpha only (blog ignored); de in beta off with its icon
     *   URL; 403 without the permission.
     */
    public function test_list_with_where_each_language_is_offered(): void
    {
        $this->testApps();
        $this->store([
            'languages' => [['code' => 'cz', 'name' => 'Čeština'], ['code' => 'en', 'name' => 'English'], ['code' => 'de', 'name' => 'Deutsch', 'icon_path' => 'translation_images/core/de.png']],
            'modules'   => [
                'alpha' => [['code' => 'cz', 'active' => true], ['code' => 'en', 'active' => true]],
                'beta'  => [['code' => 'de', 'active' => false]],
                'blog'  => [['code' => 'en', 'active' => true]],
            ],
        ]);
        $this->signIn($this->userWith(['core-languages-view']));

        $data = collect($this->getJson('/api/core/languages')->assertOk()->json('data'))->keyBy('code');

        $this->assertSame(['cz', 'en', 'de'], $data->keys()->all());
        $this->assertTrue($data['cz']['isBuiltIn']);
        $of = fn (string $code) => $data[$code]['apps'];
        $this->assertSame([['module' => 'alpha', 'active' => true], ['module' => 'beta', 'active' => true]], $of('cz'));
        $this->assertSame([['module' => 'alpha', 'active' => true]], $of('en'));
        $this->assertSame([['module' => 'beta', 'active' => false]], $of('de'));
        $this->assertStringEndsWith('/storage/translation_images/core/de.png', $data['de']['iconUrl']);
        // a language switched on only in a removed application is not shown to visitors anywhere
        $this->assertSame(['cz', 'en'], LanguageCatalog::activeCodesOfAll());

        $this->signIn($this->user());
        $this->getJson('/api/core/languages')->assertStatus(403);
    }

    /**
     * @description Adding a language: 2 lowercase letters, a name (tags stripped), an optional
     *   raster icon stored with the extension of its content; a code already there is refused; no
     *   application offers it yet; logged.
     * @input POST sk 'Slovenčina' + PNG named flag.html; POST sk again; codes 'SK', 'tur', '';
     *   name '<b></b>'; an SVG icon; without core-languages-create.
     * @output 201 {code sk, apps []}, icon .png stored; 422 duplicate; 422 code ×3; 422 name; 422
     *   icon; 403; core log 'Language added: sk (Slovenčina)'.
     */
    public function test_adding_a_language(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $samples = $this->polyglotSamples();

        $created = $this->post('/api/core/languages', ['code' => 'sk', 'name' => 'Slovenčina', 'icon' => $this->contentUpload('flag.html', $samples['png'])], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.code', 'sk')->assertJsonPath('data.apps', [])->json('data');
        $this->assertStringEndsWith('.png', $created['iconUrl']);
        $icon = collect($this->stored()['languages'])->firstWhere('code', 'sk')['icon_path'];
        $this->assertStringStartsWith('translation_images/core/sk_', $icon);
        Storage::disk('public')->assertExists($icon);
        $this->assertSame(['cz', 'en', 'sk'], LanguageCatalog::codes());
        $this->assertTrue(CoreLog::where('description', 'Language added: sk (Slovenčina)')->exists());

        $this->postJson('/api/core/languages', ['code' => 'sk', 'name' => 'Again'])->assertStatus(422)->assertJsonValidationErrors(['code']);
        foreach (['SK', 'tur', ''] as $code) {
            $this->postJson('/api/core/languages', ['code' => $code, 'name' => 'X'])->assertStatus(422)->assertJsonValidationErrors(['code']);
        }
        $this->postJson('/api/core/languages', ['code' => 'hu', 'name' => '<b></b>'])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $svg = UploadedFile::fake()->createWithContent('flag.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->post('/api/core/languages', ['code' => 'hu', 'name' => 'Magyar', 'icon' => $svg], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['icon']);
        $this->assertNull(LanguageCatalog::find('hu'));

        $this->signIn($this->userWith(['core-languages-view']));
        $this->postJson('/api/core/languages', ['code' => 'hu', 'name' => 'Magyar'])->assertStatus(403);
    }

    /**
     * @description Renaming and the icon: the name everywhere (also the module lists), a new icon
     *   replaces and deletes the old file, no file removes the icon; the extension of the content;
     *   unknown code 404; without core-languages-update 403.
     * @input catalog cz, en (icon old.png); PUT en 'English (UK)'; POST en/icon WebP named flag.js;
     *   POST en/icon without a file; PUT xx; account with view only.
     * @output name in GET languages/web; icon .webp, old.png deleted; then no icon, file deleted;
     *   404; 403.
     */
    public function test_renaming_and_the_icon(): void
    {
        Storage::disk('public')->put('translation_images/core/old.png', 'o');
        $this->store(['languages' => [['code' => 'cz', 'name' => 'Čeština'], ['code' => 'en', 'name' => 'English', 'icon_path' => 'translation_images/core/old.png']], 'modules' => ['web' => [['code' => 'en', 'active' => true]]]]);
        $this->signIn($this->userWith(self::ALL));

        $this->putJson('/api/core/languages/en', ['name' => 'English (UK)'])->assertOk()->assertJsonPath('data.name', 'English (UK)');
        $this->getJson('/api/languages/web')->assertJsonPath('data.1.name', 'English (UK)');

        $this->post('/api/core/languages/en/icon', ['icon' => $this->contentUpload('flag.js', $this->polyglotSamples()['webp_js'])], ['Accept' => 'application/json'])->assertOk();
        $icon = LanguageCatalog::find('en')['icon_path'];
        $this->assertStringEndsWith('.webp', $icon);
        Storage::disk('public')->assertMissing('translation_images/core/old.png');

        $this->postJson('/api/core/languages/en/icon', [])->assertOk()->assertJsonPath('data.iconUrl', null);
        $this->assertNull(LanguageCatalog::find('en')['icon_path']);
        Storage::disk('public')->assertMissing($icon);

        $this->putJson('/api/core/languages/xx', ['name' => 'X'])->assertStatus(404);
        $this->signIn($this->userWith(['core-languages-view']));
        $this->putJson('/api/core/languages/en', ['name' => 'X'])->assertStatus(403);
        $this->postJson('/api/core/languages/en/icon', [])->assertStatus(403);
    }

    /**
     * @description Deleting a language from the whole installation: from every module that offered
     *   it (their texts files and content), and from the core content - company profile texts,
     *   page titles of every area, the order e-mail of the project portal (central languages), the
     *   drafts of the legal documents; the published legal versions stay; every application
     *   following the deleted language (its own module or the central languages) is told so
     *   (AppManifest::languageDeleted - the content of the applications is tested by them).
     *   Czech 403, unknown 404, without core-languages-delete 403; logged.
     * @input test applications; catalog cz, de (icon); alpha [cz, de] + alpha/de.json, beta [cz,
     *   de] + beta/de.json; page titles alpha + beta, site tagline with cz + de; a de draft section
     *   and a published de version; DELETE core/languages/de; cz; xx; without the permission.
     * @output de gone from the catalog and both modules, both files and the icon deleted; alpha and
     *   the central-language application told about de once (beta does not offer it); no de in the
     *   core content; de draft deleted, de version kept; core log; 403; 404; 403.
     */
    public function test_deleting_a_language_everywhere(): void
    {
        $this->testApps();
        Storage::disk('public')->put('translation_images/core/de.png', 'd');
        $this->store([
            'languages' => [['code' => 'cz', 'name' => 'Čeština'], ['code' => 'de', 'name' => 'Deutsch', 'icon_path' => 'translation_images/core/de.png']],
            'modules'   => ['alpha' => [['code' => 'cz', 'active' => true], ['code' => 'de', 'active' => false]], 'beta' => [['code' => 'cz', 'active' => true]]],
        ]);
        foreach (['alpha', 'beta'] as $module) {
            File::ensureDirectoryExists($this->storage . "/app/public/translations/{$module}");
            File::put($this->storage . "/app/public/translations/{$module}/de.json", '{}');
        }
        $texts = ['cz' => 'CZ', 'de' => 'DE'];
        foreach (['alpha' => 'home', 'beta' => 'cart'] as $area => $key) {
            tap(new PageTitle())->forceFill(['area' => $area, 'page_key' => $key, 'route_path' => '/', 'sort_order' => 1, 'title_i18n' => $texts])->save();
        }
        $site = SiteSetting::forceCreate(['company_name' => 'Acme', 'contact_email' => 'info@acme.cz', 'brand_tagline_i18n' => $texts]);
        $type = DocumentType::forceCreate(['slug' => 'gdpr', 'title' => 'GDPR']);
        DocumentSection::create(['document_type_id' => $type->id, 'position' => 1, 'heading' => 'H', 'content' => 'C', 'lang' => 'de']);
        DocumentSection::create(['document_type_id' => $type->id, 'position' => 1, 'heading' => 'H', 'content' => 'C', 'lang' => 'cz']);
        DocumentVersion::create(['document_type_id' => $type->id, 'lang' => 'de', 'version' => 1, 'effective_from' => '2026-01-01',
            'published_at' => now(), 'auto_numbering' => true, 'sections' => [['heading' => 'H', 'content' => 'C']], 'hash' => 'h', 'source_hash' => 'h']);

        $this->signIn($this->userWith(['core-languages-view']));
        $this->deleteJson('/api/core/languages/de')->assertStatus(403);

        $this->signIn($this->userWith(self::ALL));
        $this->deleteJson('/api/core/languages/de')->assertNoContent();

        $this->assertSame(['cz'], LanguageCatalog::codes());
        $stored = $this->stored();
        $this->assertSame(['cz'], array_column($stored['modules']['alpha'], 'code'));
        $this->assertSame(['cz'], array_column($stored['modules']['beta'], 'code'));
        $this->assertFalse(File::exists($this->storage . '/app/public/translations/alpha/de.json'));
        $this->assertTrue(File::exists($this->storage . '/app/public/translations/beta/de.json'));
        Storage::disk('public')->assertMissing('translation_images/core/de.png');
        $this->assertSame(['de'], LanguageAlphaApp::$deleted);
        $this->assertSame(['de'], LanguageCoreApp::$deleted);
        $this->assertSame([['cz' => 'CZ'], ['cz' => 'CZ']], PageTitle::orderBy('id')->pluck('title_i18n')->all());
        $this->assertSame(['cz' => 'CZ'], $site->fresh()->brand_tagline_i18n);
        $this->assertSame(['cz'], DocumentSection::pluck('lang')->all());
        $this->assertSame(1, DocumentVersion::where('lang', 'de')->count());
        $this->assertTrue(CoreLog::where('description', 'Language deleted: de (Deutsch)')->exists());

        $this->deleteJson('/api/core/languages/cz')->assertStatus(403)->assertJson(['message' => 'Built-in languages cannot be deleted.']);
        $this->deleteJson('/api/core/languages/xx')->assertStatus(404);
    }

    /**
     * @description The catalog reads the former flat file: the first entry of a code gives its
     *   name, the first icon its icon, an entry without a module belonged to the web; Czech is
     *   always in the catalog and first in every module; no file = cz + en.
     * @input flat: en (web, no icon, 'English'), en (shop, icon, 'Anglicky'), de (no module, on),
     *   SK (shop); then no file.
     * @output catalog cz, en (English, icon of shop), de, sk; web [cz on, en, de on]; shop [cz on,
     *   en, sk]; then catalog [cz, en] and web [cz on, en on].
     */
    public function test_the_catalog_reads_the_former_file(): void
    {
        $this->store([
            ['code' => 'en', 'module' => 'web', 'name' => 'English', 'active' => false],
            ['code' => 'en', 'module' => 'shop', 'name' => 'Anglicky', 'icon_path' => 'translation_images/shop/en.png'],
            ['code' => 'de', 'name' => 'Deutsch', 'active' => true],
            ['code' => 'SK', 'module' => 'shop', 'name' => 'Slovenčina'],
        ]);

        $state = LanguageCatalog::state();
        $this->assertSame(['cz', 'en', 'de', 'sk'], array_column($state['languages'], 'code'));
        $this->assertSame(['English', 'translation_images/shop/en.png'], [$state['languages'][1]['name'], $state['languages'][1]['icon_path']]);
        $this->assertSame([['code' => 'cz', 'active' => true], ['code' => 'en', 'active' => false], ['code' => 'de', 'active' => true]], $state['modules']['web']);
        $this->assertSame(['cz', 'en', 'sk'], array_column($state['modules']['shop'], 'code'));

        File::delete(LanguageCatalog::path());
        $this->assertSame(['cz', 'en'], LanguageCatalog::codes());
        $this->assertSame([true, true], array_column(LanguageCatalog::moduleLanguages('web'), 'active'));
    }

    /**
     * @description Migration: the flat file becomes the catalog + modules (what each application
     *   offered and switched on stays); the permissions are added; holders of a translation
     *   permission get view / create / update (not delete); a second run changes nothing.
     * @input flat file web cz + en (on), shop cz + de (off, icon); a role with
     *   web-edit-website-update, an account with shop-edit-eshop-update; the migration up twice.
     * @output file {languages: cz, en, de (icon); modules web [cz on, en on], shop [cz on, de off]};
     *   4 permission keys; role and account have view / create / update, no delete.
     */
    public function test_the_migration(): void
    {
        $this->store([
            ['code' => 'cz', 'module' => 'web', 'name' => 'Čeština', 'active' => true, 'isBuiltIn' => true],
            ['code' => 'en', 'module' => 'web', 'name' => 'English', 'active' => true],
            ['code' => 'cz', 'module' => 'shop', 'name' => 'Čeština', 'active' => true, 'isBuiltIn' => true],
            ['code' => 'de', 'module' => 'shop', 'name' => 'Deutsch', 'active' => false, 'icon_path' => 'translation_images/shop/de.png'],
        ]);
        DB::table('core_permissions')->whereIn('permission_key', self::ALL)->delete();
        $editor = $this->userWith(['web-edit-website-update']);
        $shopEditor = $this->userWith([]);
        $shopKey = DB::table('core_permissions')->where('permission_key', 'shop-edit-eshop-update')->value('id')
            ?? DB::table('core_permissions')->insertGetId(['permission_key' => 'shop-edit-eshop-update', 'description' => 'x', 'module' => 'shop']);
        DB::table('user_permissions')->insert(['user_id' => $shopEditor->id, 'permission_id' => $shopKey]);

        $migration = require database_path('migrations/2026_11_30_000005_central_languages.php');
        $migration->up();
        $migration->up();

        $stored = $this->stored();
        $this->assertSame(['cz', 'en', 'de'], array_column($stored['languages'], 'code'));
        $this->assertSame('translation_images/shop/de.png', $stored['languages'][2]['icon_path']);
        $this->assertSame([['code' => 'cz', 'active' => true], ['code' => 'en', 'active' => true]], $stored['modules']['web']);
        $this->assertSame([['code' => 'cz', 'active' => true], ['code' => 'de', 'active' => false]], $stored['modules']['shop']);
        $this->assertSame(4, DB::table('core_permissions')->whereIn('permission_key', self::ALL)->count());
        $granted = ['core-languages-create', 'core-languages-update', 'core-languages-view'];
        $languageKeys = fn ($user) => collect($user->fresh()->permissions)->filter(fn ($key) => str_starts_with($key, 'core-languages'))->sort()->values()->all();
        $this->assertSame($granted, $languageKeys($editor));
        $this->assertSame($granted, $languageKeys($shopEditor));
    }
}

/**
 * @description Test application with its own languages (translation module `alpha`); records the
 *   languages it was told were deleted.
 */
class LanguageAlphaApp extends AppManifest
{
    /** @var array<int, string> Codes passed to languageDeleted(). */
    public static array $deleted = [];

    /** @description Test id. */
    public function id(): string
    {
        return 'alpha';
    }

    /** @description Test tab permission. */
    public function tabPermission(): string
    {
        return 'view-alpha';
    }

    /** @description The core log (any log model). */
    public function logModel(): string
    {
        return CoreLog::class;
    }

    /** @description It edits its translations - so it chooses its own languages. */
    public function translationPermission(): ?string
    {
        return 'translate-alpha';
    }

    /** @description Records the deleted language. */
    public function languageDeleted(string $code): void
    {
        static::$deleted[] = $code;
    }
}

/**
 * @description Second test application with its own languages (module `beta`, never told about
 *   a language it does not offer).
 */
final class LanguageBetaApp extends LanguageAlphaApp
{
    /** @description Test id. */
    public function id(): string
    {
        return 'beta';
    }

    /** @description Fails the test when called (beta does not offer the deleted language). */
    public function languageDeleted(string $code): void
    {
        throw new \LogicException("beta was told about {$code}");
    }
}

/**
 * @description Test application whose texts follow the central languages (CORE_LANGUAGES).
 */
final class LanguageCoreApp extends AppManifest
{
    /** @var array<int, string> Codes passed to languageDeleted(). */
    public static array $deleted = [];

    /** @description Test id. */
    public function id(): string
    {
        return 'core-texts';
    }

    /** @description Test tab permission. */
    public function tabPermission(): string
    {
        return 'view-core-texts';
    }

    /** @description The core log (any log model). */
    public function logModel(): string
    {
        return CoreLog::class;
    }

    /** @description Its texts use the central languages. */
    public function languageModule(): string
    {
        return AppManifest::CORE_LANGUAGES;
    }

    /** @description Records the deleted language. */
    public function languageDeleted(string $code): void
    {
        self::$deleted[] = $code;
    }
}
