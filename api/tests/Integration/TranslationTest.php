<?php

/**
 * @file TranslationTest.php
 * @path api/tests/Integration/TranslationTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the translations (TranslationController): public language
 *   list and translation files, saving translations with a change summary, the languages each
 *   module offers from the central catalog, a module no longer offering a language, and the path
 *   checks of module / language codes (the catalog itself: CoreLanguageTest).
 * @dependencies
 * - Tests\TestCase; a temporary storage folder (useStoragePath) + Storage fake (public disk).
 */

namespace Tests\Integration;

use App\Models\Core\CoreLog;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Web\Models\WebLog;
use App\Apps\Web\Models\WebSiteSetting;
use App\Apps\Web\Support\RawRequestEmailTemplate;
use App\Apps\ProjectPortal\Models\ProjectPortalSetting;
use App\Apps\ProjectPortal\Support\SalesOrderEmailTemplate;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * @description /api/languages/*, /api/translations/*, /api/save_translations/*.
 */
class TranslationTest extends TestCase
{
    /** @var string Temporary storage folder of the test (translations are real files). */
    private string $storage;

    /** @var string[] Permission of the translation editors. */
    /** @var string[] Editor of both modules (each write checks the module's own permission, finding #32). */
    private const EDITOR = ['web-edit-website-update', 'shop-edit-eshop-update'];

    /**
     * @description Points storage_path() to an empty temporary folder and fakes the public disk.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . '/rpsw-translations-' . uniqid();
        File::makeDirectory($this->storage . '/app/public', 0755, true);
        $this->app->useStoragePath($this->storage);
        Storage::fake('public');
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
     * @description Path of a file below the temporary translations folder.
     * @param string $relative Relative path, e.g. 'web/cz.json'.
     * @return string
     */
    private function file(string $relative): string
    {
        return $this->storage . '/app/public/translations/' . $relative;
    }

    /**
     * @description Fills every text of the confirmation e-mails (inquiry, portal order, e-shop
     *   order) in a language (the built-in texts) - a language is switched on only with them.
     * @param string $lang Language code.
     * @return void
     */
    private function completeEmails(string $lang): void
    {
        $templates = [
            [WebSiteSetting::class, RawRequestEmailTemplate::class, ['is_web_active' => true]],
            [ProjectPortalSetting::class, SalesOrderEmailTemplate::class, []],
            [ShopSiteSetting::class, ShopOrderEmailTemplate::class, ['is_shop_active' => true]],
        ];
        foreach ($templates as [$model, $template, $attributes]) {
            $settings = $model::query()->first() ?? new $model($attributes);
            $labels = $settings->{$template::PREFIX . '_labels_i18n'} ?? [];
            foreach ($template::DEFAULTS as $key => $text) {
                if (in_array($key, $template::FLAT, true)) {
                    $column = $template::PREFIX . "_{$key}_i18n";
                    $settings->{$column} = array_merge($settings->{$column} ?? [], [$lang => $text]);
                } else {
                    $labels[$lang][$key] = $text;
                }
            }
            $settings->{$template::PREFIX . '_labels_i18n'} = $labels;
            $settings->save();
        }
    }

    /**
     * @description Writes languages.json in the former flat shape (one entry per module and
     *   language) - read as the catalog + the modules (LanguageCatalog converts it).
     * @param array<int, array<string, mixed>> $languages Entries.
     * @return void
     */
    private function languages(array $languages): void
    {
        File::ensureDirectoryExists(dirname($this->file('languages.json')));
        File::put($this->file('languages.json'), json_encode($languages));
    }

    /**
     * @description Writes languages.json in the current shape.
     * @param array<int, array<string, mixed>> $languages Catalog entries.
     * @param array<string, array<int, array<string, mixed>>> $modules Module => [{code, active}].
     * @return void
     */
    private function catalog(array $languages, array $modules): void
    {
        File::ensureDirectoryExists(dirname($this->file('languages.json')));
        File::put($this->file('languages.json'), json_encode(['languages' => $languages, 'modules' => $modules]));
    }

    /**
     * @description Upload of a JSON file (`upload: true`) is compared with the primary language:
     *   missing / extra keys → 422 with the key lists and counts, nothing written; matching keys →
     *   saved, empty texts of another language left out (they stay missing), empty Czech texts
     *   kept; the log says "Upload". Without a primary file nothing is compared; a plain save is
     *   never compared (the editor saves only what a language has).
     * @input cz {home: {title, text}, items: [a, b]}; uploads of en with a missing key + an extra
     *   key; en complete with empty text; cz with empty text; plain save of en with one key.
     * @output 422 missing [home.text], unexpected [home.extra], counts 1/1, file unchanged; 200
     *   en {home: {title}, items}; 200 cz keeps the empty "text"; log "Upload en.json"; plain save 200.
     */
    public function test_upload_must_match_the_primary_language(): void
    {
        $this->signIn($this->userWith(self::EDITOR));
        $this->postJson('/api/save_translations/web', ['lang' => 'de', 'data' => ['x' => 'y'], 'upload' => true])->assertOk(); // no cz yet
        File::put($this->file('web/cz.json'), json_encode(['home' => ['title' => 'Domů', 'text' => 'Text'], 'items' => ['a', 'b']]));
        File::put($this->file('web/en.json'), json_encode(['home' => ['title' => 'Old']]));

        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'upload' => true, 'data' => ['home' => ['title' => 'Home', 'extra' => 'X'], 'items' => ['a', 'b']]])
            ->assertStatus(422)
            ->assertJson(['missing' => ['home.text'], 'unexpected' => ['home.extra'], 'missing_count' => 1, 'unexpected_count' => 1]);
        $this->assertSame(['home' => ['title' => 'Old']], json_decode(File::get($this->file('web/en.json')), true));

        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'upload' => true, 'data' => ['home' => ['title' => 'Home', 'text' => ' '], 'items' => ['A', 'B']]])->assertOk();
        $this->assertSame(['home' => ['title' => 'Home'], 'items' => ['A', 'B']], json_decode(File::get($this->file('web/en.json')), true));
        $this->assertTrue(\App\Apps\Web\Models\WebLog::where('description', 'like', 'Upload en.json%')->exists());

        $this->postJson('/api/save_translations/web', ['lang' => 'cz', 'upload' => true, 'data' => ['home' => ['title' => 'Domů', 'text' => ''], 'items' => ['a', 'b']]])->assertOk();
        $czech = json_decode(File::get($this->file('web/cz.json')), true);
        $this->assertArrayHasKey('text', $czech['home']); // kept as an empty text (null after the request middleware)
        $this->assertEmpty($czech['home']['text']);

        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'data' => ['home' => ['title' => 'Only']]])->assertOk();
    }

    /**
     * @description Saving translations: creates the folder and file, logs a summary of new and
     *   changed keys (nested, cut at 200 chars), says when nothing changed; the public endpoint
     *   returns the file; validation of the language code.
     * @input POST web cz {home: {title: …}}; POST changed title + new keys (long); POST same again;
     *        POST en with 20 keys; GET translations/web/cz and /de; invalid lang values.
     * @output 200 detected 1 / 3 / 0; log "NEW:home(…" / "CHNG:home.title(…->…)" /
     *   "no value changes"; 20 new keys → summary cut to 200 chars + '...'; GET returns the data /
     *   404; 422 for 'c', '../x', 'english'; a text with `<br>` / a script saved as plain text.
     */
    public function test_save_and_show_translations(): void
    {
        $this->signIn($this->userWith(self::EDITOR));

        $this->postJson('/api/save_translations/web', ['lang' => 'cz', 'data' => ['home' => ['title' => 'Domů']]])->assertOk()->assertJson(['data' => ['detected_changes' => 1]]);
        $this->assertSame(['home' => ['title' => 'Domů']], json_decode(File::get($this->file('web/cz.json')), true));
        $this->assertTrue(WebLog::where('description', 'like', 'Update cz.json: NEW:home([Array])%')->exists());

        $long = str_repeat('x', 300);
        $this->postJson('/api/save_translations/web', ['lang' => 'cz', 'data' => ['home' => ['title' => 'Úvod', 'text' => $long], 'footer' => $long]])
            ->assertOk()->assertJsonPath('data.detected_changes', 3);
        $description = WebLog::latest('id')->value('description');
        $this->assertStringContainsString('CHNG:home.title(Domů->Úvod)', $description);
        $this->assertStringContainsString('NEW:footer(xxxxxxxxxxxxxxx)', $description);
        $this->postJson('/api/save_translations/web', ['lang' => 'cz', 'data' => ['home' => ['title' => 'Úvod', 'text' => $long], 'footer' => $long]])->assertJsonPath('data.detected_changes', 0);
        $this->assertSame('Update cz.json (no value changes detected)', WebLog::latest('id')->value('description'));
        $many = array_fill_keys(array_map(fn ($i) => "key{$i}", range(1, 20)), 'value');
        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'data' => $many])->assertJsonPath('data.detected_changes', 20);
        $summary = WebLog::latest('id')->value('description');
        $this->assertStringEndsWith('...', $summary);
        $this->assertSame(200, mb_strlen($summary) - mb_strlen('Update en.json: '));

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/translations/web/cz')->assertOk()->assertJsonPath('data.home.title', 'Úvod');
        $this->getJson('/api/translations/web/de')->assertStatus(404)->assertJson(['message' => 'Not found']);

        $this->signIn($this->userWith(self::EDITOR));
        foreach (['c', '../x', 'english'] as $lang) {
            $this->postJson('/api/save_translations/web', ['lang' => $lang, 'data' => ['a' => 'b']])->assertStatus(422)->assertJsonValidationErrors(['lang']);
        }
        $this->postJson('/api/save_translations/web', ['lang' => 'cz'])->assertStatus(422)->assertJsonValidationErrors(['data']);

        // plain text only: older HTML becomes new lines, any other tag (a script) is removed
        $this->postJson('/api/save_translations/web', ['lang' => 'cz', 'data' => ['home' => ['heading' => 'Jsme IT,<br>která staví', 'text' => '<script>alert(1)</script>Text']]])->assertOk();
        $this->assertSame(['home' => ['heading' => "Jsme IT,\nkterá staví", 'text' => 'alert(1)Text']], json_decode(File::get($this->file('web/cz.json')), true));
    }

    /**
     * @description Saving the changed texts of the editor (`changes`): only they are written into
     *   the stored file (texts saved meanwhile elsewhere stay), as plain text, answered as stored;
     *   a path that is no text of the module (or a group) is refused with nothing written; an
     *   unreadable stored file is never replaced by the changes; the file is replaced at once (no
     *   temporary file stays).
     * @input cz {home: {title, text}, items: [a, b]}; en {home: {title: Old}, extra: Keep};
     *   changes en home.text 'Hello<br>world'; then home.title + items.1; unknown nope.x / group
     *   home; invalid paths, data + changes together, upload with changes, too long text; en.json
     *   not valid JSON.
     * @output 200 values {home.text: "Hello\nworld"}, file {home: {title: Old, text}, extra: Keep};
     *   title + items.1 written, extra kept; 422 errors.unknown [nope.x, home] count 2, file unchanged;
     *   422 changes.0.path / data / upload / changes.0.value; 500 with the file unchanged; no *.tmp.
     */
    public function test_save_changes_merges_into_the_stored_texts(): void
    {
        $this->signIn($this->userWith(self::EDITOR));
        File::ensureDirectoryExists($this->file('web'));
        File::put($this->file('web/cz.json'), json_encode(['home' => ['title' => 'Domů', 'text' => 'Text'], 'items' => ['a', 'b']]));
        File::put($this->file('web/en.json'), json_encode(['home' => ['title' => 'Old'], 'extra' => 'Keep']));
        $stored = fn () => json_decode(File::get($this->file('web/en.json')), true);

        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'changes' => [['path' => 'home.text', 'value' => 'Hello<br>world']]])
            ->assertOk()->assertJsonPath('data.values', ['home.text' => "Hello\nworld"])->assertJsonPath('data.detected_changes', 1);
        $this->assertSame(['home' => ['title' => 'Old', 'text' => "Hello\nworld"], 'extra' => 'Keep'], $stored());

        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'changes' => [['path' => 'home.title', 'value' => 'Home'], ['path' => 'items.1', 'value' => 'B']]])->assertOk();
        $this->assertSame(['home' => ['title' => 'Home', 'text' => "Hello\nworld"], 'extra' => 'Keep', 'items' => [1 => 'B']], $stored());
        $this->assertTrue(WebLog::where('description', 'like', 'Update en.json: CHNG:home.title(Old->Home)%')->exists());

        $before = File::get($this->file('web/en.json'));
        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'changes' => [['path' => 'nope.x', 'value' => 'x'], ['path' => 'home', 'value' => 'x'], ['path' => 'extra', 'value' => 'ok']]])
            ->assertStatus(422)->assertJsonPath('errors.unknown', ['nope.x', 'home'])->assertJsonPath('errors.unknown_count', 2);
        $this->assertSame($before, File::get($this->file('web/en.json')));

        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'changes' => [['path' => 'a..b', 'value' => 'x']]])->assertStatus(422)->assertJsonValidationErrors(['changes.0.path']);
        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'changes' => [['path' => 'extra', 'value' => 'x']], 'data' => ['a' => 'b']])->assertStatus(422)->assertJsonValidationErrors(['data']);
        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'changes' => [['path' => 'extra', 'value' => 'x']], 'upload' => true])->assertStatus(422)->assertJsonValidationErrors(['upload']);
        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'changes' => [['path' => 'extra', 'value' => str_repeat('x', 10001)]]])->assertStatus(422)->assertJsonValidationErrors(['changes.0.value']);
        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'changes' => []])->assertStatus(422)->assertJsonValidationErrors(['data']);

        File::put($this->file('web/en.json'), '{bad');
        Exceptions::fake();
        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'changes' => [['path' => 'home.title', 'value' => 'X']]])->assertStatus(500);
        $this->assertSame('{bad', File::get($this->file('web/en.json')));
        $this->assertSame([], glob($this->file('web/*.tmp')));
    }

    /**
     * @description A text saved meanwhile elsewhere is not overwritten unknowingly: a change whose
     *   `base` is no longer the stored text answers 409 with the stored version and writes nothing
     *   (also the other changes); the same base passes; `force` overwrites; without `base` no check.
     * @input en {home: {title: Theirs, text: T}}; changes title (base Old) + text (base T); the
     *   same with base Theirs; force; no base
     * @output 409 errors.conflicts [{home.title, Theirs}] count 1, file unchanged; 200 written; 200 with
     *   force; 200 without base
     */
    public function test_save_changes_refuses_texts_changed_meanwhile(): void
    {
        $this->signIn($this->userWith(self::EDITOR));
        File::ensureDirectoryExists($this->file('web'));
        File::put($this->file('web/cz.json'), json_encode(['home' => ['title' => 'Domů', 'text' => 'Text']]));
        File::put($this->file('web/en.json'), json_encode(['home' => ['title' => 'Theirs', 'text' => 'T']]));
        $before = File::get($this->file('web/en.json'));

        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'changes' => [
            ['path' => 'home.title', 'value' => 'Mine', 'base' => 'Old'],
            ['path' => 'home.text', 'value' => 'T2', 'base' => 'T'],
        ]])->assertStatus(409)->assertJsonPath('errors.conflicts', [['path' => 'home.title', 'value' => 'Theirs']])->assertJsonPath('errors.conflict_count', 1);
        $this->assertSame($before, File::get($this->file('web/en.json')));

        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'changes' => [['path' => 'home.title', 'value' => 'Mine', 'base' => 'Theirs']]])->assertOk();
        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'force' => true, 'changes' => [['path' => 'home.title', 'value' => 'Forced', 'base' => 'Old']]])->assertOk();
        $this->assertSame('Forced', json_decode(File::get($this->file('web/en.json')), true)['home']['title']);
        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'changes' => [['path' => 'home.title', 'value' => 'Plain', 'base' => null], ['path' => 'home.text', 'value' => 'X']]])->assertStatus(409);
        $this->postJson('/api/save_translations/web', ['lang' => 'en', 'changes' => [['path' => 'home.text', 'value' => 'X']]])->assertOk();
    }

    /**
     * @description The public pages get the texts of a language complete: every key of Czech, a
     *   missing / empty text 'Cannot load text' (also without a file of the language) - never a
     *   Czech text; the editors get the stored texts (404 without a file).
     *   A flag (true / false - cells of the price table) is a value: it stays, also false.
     * @input cz {home: {title, text}, items: [a, b], flags: {yes, no}}; en {home: {title: Home,
     *   text: ''}, extra: X, flags: {yes: true, no: false}}; GET en / en?complete=1 / de?complete=1 / de
     * @output stored en; complete en {home: {Home, Cannot load text}, items: [Cannot…, Cannot…],
     *   extra: X, flags: {true, false}}; de all 'Cannot load text'; de 404
     */
    public function test_public_texts_are_complete_without_another_language(): void
    {
        File::ensureDirectoryExists($this->file('web'));
        File::put($this->file('web/cz.json'), json_encode(['home' => ['title' => 'Domů', 'text' => 'Text'], 'items' => ['a', 'b'], 'flags' => ['yes' => true, 'no' => false]]));
        File::put($this->file('web/en.json'), json_encode(['home' => ['title' => 'Home', 'text' => ''], 'extra' => 'X', 'flags' => ['yes' => true, 'no' => false]]));
        $missing = 'Cannot load text';

        $this->getJson('/api/translations/web/en')->assertOk()->assertExactJson(['data' => ['home' => ['title' => 'Home', 'text' => ''], 'extra' => 'X', 'flags' => ['yes' => true, 'no' => false]]]);
        $this->getJson('/api/translations/web/en?complete=1')->assertOk()
            ->assertExactJson(['data' => ['home' => ['title' => 'Home', 'text' => $missing], 'extra' => 'X', 'items' => [$missing, $missing], 'flags' => ['yes' => true, 'no' => false]]]);
        $this->getJson('/api/translations/web/de?complete=1')->assertOk()
            ->assertExactJson(['data' => ['home' => ['title' => $missing, 'text' => $missing], 'items' => [$missing, $missing], 'flags' => ['yes' => $missing, 'no' => $missing]]]);
        $this->getJson('/api/translations/web/de')->assertStatus(404);
    }

    /**
     * @description A module without any server copy yet (a new application right after the update,
     *   before `translations:sync`) gives the visitors the base texts of the release instead of
     *   nothing; the editors still see the missing file; a language the release has no texts of
     *   is completed from the Czech structure. The module is any one of the release (the core
     *   does not depend on a particular application).
     * @input Empty storage; first seed module with cz.json; GET <module>/cz?complete=1,
     *   <module>/en?complete=1 (when the seed has en), <module>/cz, <module>/xx?complete=1.
     * @output cz / en: the text of the seed at the first filled key; stored cz 404; xx: that key
     *   'Cannot load text'.
     */
    public function test_public_texts_of_an_unsynced_module_come_from_the_release(): void
    {
        $seedDir = base_path('resources/translations');
        $module = collect(File::directories($seedDir))->map(fn (string $dir) => basename($dir))
            ->first(fn (string $name) => File::exists("{$seedDir}/{$name}/cz.json"));
        if ($module === null) {
            $this->markTestSkipped('The release has no module with base texts.');
        }
        $seed = fn (string $lang) => Arr::dot(json_decode((string) File::get("{$seedDir}/{$module}/{$lang}.json"), true));
        $cz = $seed('cz');
        $key = collect($cz)->search(fn ($text) => is_string($text) && trim($text) !== '');

        $this->getJson("/api/translations/{$module}/cz?complete=1")->assertOk()->assertJsonPath("data.{$key}", $cz[$key]);
        if (File::exists("{$seedDir}/{$module}/en.json")) {
            $en = $seed('en');
            $expected = is_string($en[$key] ?? null) && trim($en[$key]) !== '' ? $en[$key] : 'Cannot load text';
            $this->getJson("/api/translations/{$module}/en?complete=1")->assertOk()->assertJsonPath("data.{$key}", $expected);
        }
        $this->getJson("/api/translations/{$module}/cz")->assertStatus(404);
        $this->getJson("/api/translations/{$module}/xx?complete=1")->assertOk()->assertJsonPath("data.{$key}", 'Cannot load text');
    }

    /**
     * @description A language other than Czech is switched on only complete: what it lacks per part
     *   (texts, page titles, content of the applications - also the texts of the confirmation
     *   e-mails of the inquiries and the portal orders) is listed for the window "Jazyky"; a
     *   switch-on of an incomplete language is refused (422 with the parts, nothing saved), of a
     *   complete one saved; switching off and keeping an active language as it is are free.
     * @input cz {a, b}; languages web cz, en (off), de (on, incomplete - an update added a text);
     *   en with a only; GET completeness; switch en on; fill en texts; switch en on; fill the en
     *   e-mails; switch en on; de stays on, en off
     * @output completeness en {texts: 1, inquiry_email: 12, portal_order_email: 14}, de {texts: 2};
     *   422 errors.incomplete {en: {texts: 1, …}}, en still off; with the texts only 422
     *   {inquiry_email, portal_order_email}; then 204, en on; de kept on (not a switch-on); 204
     *   switching en off
     */
    public function test_a_language_is_switched_on_only_complete(): void
    {
        $this->signIn($this->userWith(self::EDITOR));
        File::ensureDirectoryExists($this->file('web'));
        File::put($this->file('web/cz.json'), json_encode(['a' => 'A', 'b' => 'B']));
        File::put($this->file('web/en.json'), json_encode(['a' => 'A en']));
        $this->languages([
            ['code' => 'cz', 'name' => 'Čeština', 'module' => 'web', 'active' => true, 'isBuiltIn' => true],
            ['code' => 'en', 'name' => 'English', 'module' => 'web', 'active' => false],
            ['code' => 'de', 'name' => 'Deutsch', 'module' => 'web', 'active' => true],
        ]);
        \App\Models\Legal\PageTitle::query()->where('area', 'web')->delete();
        $list = fn (bool $en) => ['languages' => json_encode([
            ['code' => 'cz', 'name' => 'Čeština', 'active' => true],
            ['code' => 'en', 'name' => 'English', 'active' => $en],
            ['code' => 'de', 'name' => 'Deutsch', 'active' => true],
        ])];
        $active = fn (string $code) => collect(\App\Support\I18n\LanguageCatalog::state()['modules']['web'])->firstWhere('code', $code)['active'];

        $completeness = $this->getJson('/api/languages/web/completeness')->assertOk()->json('data');
        $this->assertSame(1, $completeness['en']['texts']);
        $this->assertSame([count(RawRequestEmailTemplate::DEFAULTS), count(SalesOrderEmailTemplate::DEFAULTS)],
            [$completeness['en']['inquiry_email'], $completeness['en']['portal_order_email']]);
        $this->assertSame(2, $completeness['de']['texts']);
        $this->assertArrayNotHasKey('cz', $completeness);

        $this->postJson('/api/languages/web', $list(true))->assertStatus(422)->assertJsonPath('errors.incomplete.en.texts', 1);
        $this->assertFalse($active('en'));

        File::put($this->file('web/en.json'), json_encode(['a' => 'A en', 'b' => 'B en']));
        $this->postJson('/api/languages/web', $list(true))->assertStatus(422)
            ->assertJsonPath('errors.incomplete.en', ['inquiry_email' => 12, 'portal_order_email' => 14]);
        $this->completeEmails('en');
        $this->postJson('/api/languages/web', $list(true))->assertNoContent();
        $this->assertTrue($active('en'));
        $this->assertTrue($active('de'));
        $this->postJson('/api/languages/web', $list(false))->assertNoContent();
        $this->assertFalse($active('en'));

        $this->app['auth']->forgetGuards();
        $this->signIn($this->userWith(['web-edit-website-view']));
        $this->getJson('/api/languages/web/completeness')->assertStatus(403);
    }

    /**
     * @description The central languages (core pages such as the legal documents): the catalog -
     *   one entry per code (a former flat file converted: the first entry of a code gives its name,
     *   the first icon its icon), `active` where an application shows it; public.
     * @input former flat languages.json: cz (web), EN (web, on), en (shop, on), de (shop, off, icon).
     * @output GET /api/languages: codes [cz, en, de], name 'English (web)', active [true, true,
     *   false], de iconUrl set, no icon_path.
     */
    public function test_languages_of_all_applications(): void
    {
        $this->languages([
            ['code' => 'cz', 'name' => 'Čeština', 'active' => true, 'module' => 'web'],
            ['code' => 'EN', 'name' => 'English (web)', 'active' => true, 'module' => 'web'],
            ['code' => 'en', 'name' => 'English (shop)', 'active' => true, 'module' => 'shop'],
            ['code' => 'de', 'name' => 'Deutsch', 'active' => false, 'module' => 'shop', 'icon_path' => 'translation_images/de.png'],
        ]);

        $data = $this->getJson('/api/languages')->assertOk()->json('data');

        $this->assertSame(['cz', 'en', 'de'], array_column($data, 'code'));
        $this->assertSame('English (web)', $data[1]['name']);
        $this->assertSame([true, true, false], array_column($data, 'active'));
        $this->assertNotNull($data[2]['iconUrl']);
        $this->assertArrayNotHasKey('icon_path', $data[2]);
        $this->getJson('/api/languages/core')->assertOk()->assertJsonPath('data.*.code', ['cz', 'en', 'de']);
    }

    /**
     * @description SECURITY: module / language codes cannot leave the translations folder - a
     *   module or code with dots never matches a route.
     * @input File storage/app/public/secret.json; '..' plain and URL-encoded (%2E%2E) as module / language
     *        in GET translations, POST save_translations, DELETE languages, POST icon; GET languages/WEB.
     * @output 404 / 405 every time (never 200 / 422 = controller reached; the old routes answered
     *   422 here); secret.json unchanged; nothing written outside translations/.
     */
    public function test_path_traversal_is_refused(): void
    {
        File::put($this->storage . '/app/public/secret.json', '{"secret":1}');
        $this->signIn($this->userWith(self::EDITOR));

        // A path with dots never reaches the controller: 404 (no route) or 405 (normalised
        // to another route) - never 200 / 422 (= the controller ran).
        $refused = fn ($response) => $this->assertContains($response->status(), [404, 405]);
        $refused($this->getJson('/api/translations/../secret'));
        $refused($this->getJson('/api/translations/%2E%2E/secret'));
        $refused($this->getJson('/api/translations/web/..'));
        $refused($this->postJson('/api/save_translations/..', ['lang' => 'cz', 'data' => ['x' => 1]]));
        $refused($this->postJson('/api/save_translations/%2E%2E', ['lang' => 'cz', 'data' => ['x' => 1]]));
        $refused($this->deleteJson('/api/languages/web/%2E%2E'));
        $refused($this->post('/api/languages/%2E%2E/en/icon', [], ['Accept' => 'application/json']));
        $this->getJson('/api/languages/WEB')->assertStatus(404);
        $this->assertSame('{"secret":1}', File::get($this->storage . '/app/public/secret.json'));
        $this->assertFalse(File::exists($this->storage . '/app/public/cz.json'));
    }

    /**
     * @description A failing write answers 500 without the server path in the message and is logged.
     * @input A folder exists where web/cz.json should be written.
     * @output 500 {message 'Saving translations failed.'}; the exception reported (core log).
     */
    public function test_save_failure(): void
    {
        $this->signIn($this->userWith(self::EDITOR));
        File::makeDirectory($this->file('web/cz.json'), 0755, true);
        Exceptions::fake();

        $this->postJson('/api/save_translations/web', ['lang' => 'cz', 'data' => ['a' => 'b']])->assertStatus(500)
            ->assertExactJson(['message' => 'Saving translations failed.']);
        // Reported with its full detail (class, file, trace) - the database log channel stores it.
        Exceptions::assertReported(\Illuminate\Contracts\Filesystem\FileNotFoundException::class);
    }

    /**
     * @description Language lists: a module that stored nothing offers the defaults (cz, en); a
     *   stored module offers its languages of the catalog (Czech always first) with the name and
     *   icon of the catalog (an icon URL, never the stored path).
     * @input No folder: POST shop [en] (creates translations/languages.json); no file: GET web /
     *   shop; catalog cz (icon), en, de with web [cz], shop [en]: GET web / shop / sales (unknown).
     * @output stored modules {shop: [cz on, en off]}, the default catalog; web [cz, en] / shop
     *   [cz, en]; web [cz with iconUrl]; shop [cz, en]; sales [cz, en]; no icon_path in the answer.
     */
    public function test_get_languages(): void
    {
        $this->signIn($this->userWith(self::EDITOR));
        $this->assertFalse(File::isDirectory($this->file('')));
        $this->postJson('/api/languages/shop', ['languages' => json_encode([['code' => 'en']])])->assertNoContent();
        $stored = json_decode(File::get($this->file('languages.json')), true);
        $this->assertSame(['shop' => [['code' => 'cz', 'active' => true], ['code' => 'en', 'active' => false]]], $stored['modules']);
        $this->assertSame(['cz', 'en'], array_column($stored['languages'], 'code'));
        File::deleteDirectory($this->file(''));

        $this->getJson('/api/languages/web')->assertOk()->assertJsonPath('data.*.code', ['cz', 'en']);
        $this->getJson('/api/languages/shop')->assertOk()->assertJsonPath('data.*.code', ['cz', 'en']);

        $this->catalog(
            [['code' => 'cz', 'name' => 'Čeština', 'icon_path' => 'translation_images/core/cz.png'], ['code' => 'en', 'name' => 'English'], ['code' => 'de', 'name' => 'Deutsch']],
            ['web' => [['code' => 'cz', 'active' => true]], 'shop' => [['code' => 'en', 'active' => true]]]
        );
        $web = $this->getJson('/api/languages/web')->assertOk()->assertJsonPath('data.*.code', ['cz'])->json('data');
        $this->assertStringEndsWith('/storage/translation_images/core/cz.png', $web[0]['iconUrl']);
        $this->assertArrayNotHasKey('icon_path', $web[0]);
        $this->assertTrue($web[0]['isBuiltIn']);
        $shop = $this->getJson('/api/languages/shop')->assertJsonPath('data.*.code', ['cz', 'en'])->json('data');
        $this->assertNull($shop[1]['iconUrl']);
        $this->getJson('/api/languages/sales')->assertJsonPath('data.*.code', ['cz', 'en']);
    }

    /**
     * @description Saving the languages a module offers: only codes of the central catalog, names /
     *   icons / built-in flags never taken from the client, Czech always kept on, the other modules
     *   untouched; invalid lists are refused; a module without languages of its own is 404.
     * @input catalog cz (icon), en, de; web [cz], shop [en on]. POST shop [{en on}, {de off}];
     *   POST web [{cz, name Česky, active false, iconUrl}]; POST shop [{sk}] (not in the catalog);
     *   invalid lists (no code, '../x', duplicate, empty, not JSON); code 'tur'; POST core / admin.
     * @output shop [cz on, en on, de off]; web [cz on]; catalog unchanged (Čeština, its icon); shop
     *   log; 422 errors.unknown [sk]; 422s; 'tur' with the readable message; 404 for core / admin.
     */
    public function test_save_languages(): void
    {
        $this->signIn($this->userWith(self::EDITOR));
        $this->completeEmails('en');  // en of the e-shop is switched on - its order e-mails complete
        $catalog = [['code' => 'cz', 'name' => 'Čeština', 'isBuiltIn' => true, 'icon_path' => 'translation_images/core/cz.png'], ['code' => 'en', 'name' => 'English', 'isBuiltIn' => false, 'icon_path' => null], ['code' => 'de', 'name' => 'Deutsch', 'isBuiltIn' => false, 'icon_path' => null]];
        $this->catalog($catalog, ['web' => [['code' => 'cz', 'active' => true]], 'shop' => [['code' => 'en', 'active' => true]]]);

        $this->postJson('/api/languages/shop', ['languages' => json_encode([['code' => 'en', 'active' => true], ['code' => 'de', 'name' => 'Ignored', 'active' => false]])])->assertNoContent();
        $this->postJson('/api/languages/web', ['languages' => json_encode([['code' => 'cz', 'name' => 'Česky', 'isBuiltIn' => false, 'active' => false, 'iconUrl' => 'http://127.0.0.1:8000/storage/x.png']])])->assertNoContent();

        $stored = json_decode(File::get($this->file('languages.json')), true);
        $this->assertSame([['code' => 'cz', 'active' => true], ['code' => 'en', 'active' => true], ['code' => 'de', 'active' => false]], $stored['modules']['shop']);
        $this->assertSame([['code' => 'cz', 'active' => true]], $stored['modules']['web']);
        $this->assertSame($catalog, $stored['languages']);
        $this->assertTrue(ShopLog::where('module', 'Languages:shop')->exists());

        $this->postJson('/api/languages/shop', ['languages' => json_encode([['code' => 'en'], ['code' => 'sk']])])
            ->assertStatus(422)->assertJsonPath('errors.unknown', ['sk']);
        foreach ([[['name' => 'No code']], [['code' => '../x', 'name' => 'X']], [['code' => 'en', 'name' => 'A'], ['code' => 'en', 'name' => 'B']], []] as $invalid) {
            $this->postJson('/api/languages/shop', ['languages' => json_encode($invalid)])->assertStatus(422)->assertJson(['message' => 'Invalid language list.']);
        }
        $this->postJson('/api/languages/shop', ['languages' => 'not json'])->assertStatus(422)->assertJsonValidationErrors(['languages']);
        $this->postJson('/api/languages/shop', ['languages' => json_encode([['code' => 'en', 'name' => 'English'], ['code' => 'tur', 'name' => 'Türkçe']])])
            ->assertStatus(422)
            ->assertJsonPath('errors', ['languages.1.code' => ['The language code must be 2 lowercase letters (e.g. sk, de, fr).']]);
        $this->signIn($this->sysadmin());
        $this->postJson('/api/languages/core', ['languages' => json_encode([['code' => 'cz']])])->assertStatus(404);
        $this->postJson('/api/languages/admin', ['languages' => json_encode([['code' => 'cz']])])->assertStatus(404);
        $this->assertSame($stored, json_decode(File::get($this->file('languages.json')), true));
    }

    /**
     * @description A module stops offering a language: its entry and texts file of that module go,
     *   the language stays in the catalog (with its icon) and in the other modules; Czech and
     *   unknown codes are refused.
     * @input catalog cz, de (icon); web [cz, de] + web/de.json; shop [cz, de]; DELETE web/de;
     *   web/cz; web/xx; core/de (unknown module).
     * @output 204, web/de.json gone, web [cz], shop [cz, de], de still in the catalog with its
     *   icon file; web log; 403; 404; 404.
     */
    public function test_destroy_language(): void
    {
        $this->signIn($this->userWith(self::EDITOR));
        Storage::disk('public')->put('translation_images/core/de.png', 'd');
        File::ensureDirectoryExists($this->file('web'));
        File::put($this->file('web/de.json'), '{}');
        $this->catalog(
            [['code' => 'cz', 'name' => 'Čeština'], ['code' => 'de', 'name' => 'Deutsch', 'icon_path' => 'translation_images/core/de.png']],
            ['web' => [['code' => 'cz', 'active' => true], ['code' => 'de', 'active' => true]], 'shop' => [['code' => 'de', 'active' => false]]]
        );

        $this->deleteJson('/api/languages/web/de')->assertNoContent();
        $this->assertFalse(File::exists($this->file('web/de.json')));
        Storage::disk('public')->assertExists('translation_images/core/de.png');
        $stored = json_decode(File::get($this->file('languages.json')), true);
        $this->assertSame(['cz'], array_column($stored['modules']['web'], 'code'));
        $this->assertSame(['cz', 'de'], array_column($stored['modules']['shop'], 'code'));
        $this->assertSame(['cz', 'de'], array_column($stored['languages'], 'code'));
        $this->assertTrue(WebLog::where('description', 'Language no longer offered: de')->exists());

        $this->deleteJson('/api/languages/web/cz')->assertStatus(403)->assertJson(['message' => 'Built-in languages cannot be deleted.']);
        $this->deleteJson('/api/languages/web/xx')->assertStatus(404);
        $this->signIn($this->sysadmin());
        $this->deleteJson('/api/languages/core/de')->assertStatus(404);
    }

    /**
     * @description The language editor needs one of the translation permissions.
     * @input Account without permission: POST save_translations/web, POST languages/web, DELETE languages/web/de.
     * @output 403 each.
     */
    public function test_permission(): void
    {
        $this->signIn($this->user());

        $this->postJson('/api/save_translations/web', ['lang' => 'cz', 'data' => ['a' => 1]])->assertStatus(403);
        $this->postJson('/api/languages/web', ['languages' => '[]'])->assertStatus(403);
        $this->deleteJson('/api/languages/web/de')->assertStatus(403);
    }

    /**
     * @description SECURITY (finding #32): each write checks the permission of the module in the URL -
     *   a web editor cannot change the shop translations / languages and vice versa; an unknown module
     *   is sysadmin-only; the denial is logged.
     * @input Web editor: save shop / save web; shop editor: languages web, icon of a central language, delete web language,
     *        save shop; editor of both: save module 'blog'; sysadmin: save 'blog'.
     * @output 403 / 200; 403 ×3 / 200; 403 'blog'; 200 for sysadmin; shop log 'update_denied' (log of the module in the URL).
     */
    public function test_module_permission(): void
    {
        $this->signIn($this->userWith(['web-edit-website-update']));
        $this->postJson('/api/save_translations/shop', ['lang' => 'cz', 'data' => ['a' => 1]])->assertStatus(403)
            ->assertJson(['message' => 'You do not have permission to edit the translations of this module.']);
        $this->postJson('/api/save_translations/web', ['lang' => 'cz', 'data' => ['a' => 1]])->assertOk();
        $this->assertSame('Denied change of the shop translations (missing shop-edit-eshop-update).',
            ShopLog::where('event_type', 'update_denied')->value('description'));

        $this->signIn($this->userWith(['shop-edit-eshop-update']));
        $this->postJson('/api/languages/web', ['languages' => json_encode([['code' => 'cz', 'name' => 'Čeština']])])->assertStatus(403);
        $this->postJson('/api/core/languages/cz/icon', [])->assertStatus(403);
        $this->deleteJson('/api/languages/web/de')->assertStatus(403);
        $this->postJson('/api/save_translations/shop', ['lang' => 'cz', 'data' => ['a' => 1]])->assertOk();

        $this->signIn($this->userWith(self::EDITOR));
        $this->postJson('/api/save_translations/blog', ['lang' => 'cz', 'data' => ['a' => 1]])->assertStatus(403);
        $this->signIn($this->sysadmin());
        $this->postJson('/api/save_translations/blog', ['lang' => 'cz', 'data' => ['a' => 1]])->assertOk();
    }

    /**
     * @description Every change is written into the audit log of its module: the e-shop
     *   translations / languages into the shop log (not the web log), the web ones into the web log.
     * @input POST shop cz translations; POST shop languages; POST web cz translations.
     * @output 2 shop log rows ("Translation:shop", "Languages:shop"), 1 web log row
     *   ("Translation:web"), no core log row.
     */
    public function test_changes_go_to_the_log_of_their_module(): void
    {
        $this->signIn($this->userWith(self::EDITOR));

        $this->postJson('/api/save_translations/shop', ['lang' => 'cz', 'data' => ['cart' => ['title' => 'Košík']]])->assertOk();
        $this->postJson('/api/languages/shop', ['languages' => json_encode([['code' => 'cz', 'name' => 'Čeština']])])->assertNoContent();
        $this->postJson('/api/save_translations/web', ['lang' => 'cz', 'data' => ['home' => ['title' => 'Domů']]])->assertOk();

        $this->assertSame(['Translation:shop', 'Languages:shop'], ShopLog::orderBy('id')->pluck('module')->all());
        $this->assertSame(['Translation:web'], WebLog::pluck('module')->all());
        $this->assertSame(0, CoreLog::count());
    }

    /**
     * @description A module that stops offering a language removes its own content in it: the web
     *   content (FAQ), the inquiry e-mail texts of the web, the page titles of the module (not of
     *   another module). The content of the central languages - the company profile texts and the
     *   order e-mail of the project portal - stays while the language is in the catalog (deleted
     *   only with it, CoreLanguageTest). Leaving a language out of the saved list does the same.
     * @input catalog cz, de, fr; web cz + de + fr, shop cz + de; FAQ category, web settings, portal
     *   settings, page titles web + shop, site settings - all with cz + de (+ fr); DELETE web/de;
     *   DELETE shop/de; save of the web list without fr.
     * @output after web/de: no de in the web content, e-mail, web title; shop title, portal e-mail
     *   and site texts keep de; after shop/de: shop title without de; after the list save: no fr
     *   in the web content / title; portal e-mail and site texts keep de and fr; cz untouched.
     */
    public function test_deleting_a_language_removes_all_its_texts(): void
    {
        $this->signIn($this->userWith(self::EDITOR));
        $this->languages([
            ['code' => 'cz', 'name' => 'Čeština', 'module' => 'web', 'isBuiltIn' => true, 'active' => true],
            ['code' => 'de', 'name' => 'Deutsch', 'module' => 'web', 'active' => true],
            ['code' => 'fr', 'name' => 'Français', 'module' => 'web', 'active' => true],
            ['code' => 'cz', 'name' => 'Čeština', 'module' => 'shop', 'isBuiltIn' => true, 'active' => true],
            ['code' => 'de', 'name' => 'Deutsch', 'module' => 'shop', 'active' => true],
        ]);
        $texts = ['cz' => 'CZ', 'de' => 'DE', 'fr' => 'FR'];
        $faq = \App\Apps\Web\Models\WebFaqCategory::forceCreate(['name_i18n' => $texts, 'sort_order' => 1]);
        $web = \App\Apps\Web\Models\WebSiteSetting::forceCreate(['raw_request_email_title_i18n' => $texts, 'raw_request_email_labels_i18n' => ['cz' => ['a' => 'A'], 'de' => ['a' => 'B']]]);
        $portal = \App\Apps\ProjectPortal\Models\ProjectPortalSetting::forceCreate(['sales_order_email_subject_i18n' => $texts]);
        $title = fn (string $area, string $key) => tap(new \App\Models\Legal\PageTitle())->forceFill(['area' => $area, 'page_key' => $key, 'route_path' => '/', 'sort_order' => 1, 'title_i18n' => $texts])->save();
        $title('web', 'home');
        $title('shop', 'cart');
        $site = \App\Models\Legal\SiteSetting::forceCreate(['company_name' => 'Acme', 'contact_email' => 'info@acme.cz', 'brand_tagline_i18n' => $texts]);
        $pageTitle = fn (string $area) => \App\Models\Legal\PageTitle::where('area', $area)->first()->title_i18n;

        $this->deleteJson('/api/languages/web/de')->assertNoContent();
        $this->assertSame(['cz' => 'CZ', 'fr' => 'FR'], $faq->fresh()->name_i18n);
        $this->assertSame(['cz' => 'CZ', 'fr' => 'FR'], $web->fresh()->raw_request_email_title_i18n);
        $this->assertSame(['cz' => ['a' => 'A']], $web->fresh()->raw_request_email_labels_i18n);
        $this->assertSame(['cz' => 'CZ', 'fr' => 'FR'], $pageTitle('web'));
        $this->assertSame($texts, $portal->fresh()->sales_order_email_subject_i18n);
        $this->assertSame($texts, $pageTitle('shop'));
        $this->assertSame($texts, $site->fresh()->brand_tagline_i18n);

        $this->deleteJson('/api/languages/shop/de')->assertNoContent();
        $this->assertSame(['cz' => 'CZ', 'fr' => 'FR'], $pageTitle('shop'));
        $this->assertSame($texts, $site->fresh()->brand_tagline_i18n);

        $this->postJson('/api/languages/web', ['languages' => json_encode([['code' => 'cz', 'active' => true]])])->assertNoContent();
        $this->assertSame(['cz' => 'CZ'], $faq->fresh()->name_i18n);
        $this->assertSame(['cz' => 'CZ'], $pageTitle('web'));
        $this->assertSame($texts, $portal->fresh()->sales_order_email_subject_i18n);
        $this->assertSame($texts, $site->fresh()->brand_tagline_i18n);
        $this->assertSame(['cz', 'de', 'fr'], \App\Support\I18n\LanguageCatalog::codes());
    }
}
