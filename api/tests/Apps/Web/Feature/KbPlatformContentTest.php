<?php
/**
 * @file KbPlatformContentTest.php
 * @path tests/Apps/Web/Feature/KbPlatformContentTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Tests of the knowledge base content about the platform (WebKbSystemContent): the
 *   shipped files are complete and fit the limits of the administration, the release migration
 *   replaces only an untouched knowledge base, the command replaces edited content on purpose
 *   (with confirmation, web log) and the texts keep only the languages of the web.
 * @dependencies
 * - Tests\TestCase; Storage fake of the public disk; the real migrations of the knowledge base.
 */

namespace Tests\Apps\Web\Feature;

use App\Apps\Web\Models\WebKbItem;
use App\Apps\Web\Models\WebKbSection;
use App\Apps\Web\Models\WebLog;
use App\Apps\Web\Support\WebKbSystemContent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class KbPlatformContentTest extends TestCase
{
    /** @var string Temporary storage directory of the test. */
    private string $storage;

    /**
     * @description Own storage with the web languages cz + en, the public disk faked and the former
     *   general content of a new installation (the create migration runs again).
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . '/kb-platform-' . bin2hex(random_bytes(6));
        mkdir($this->storage . '/app/public/translations/web', 0777, true);
        file_put_contents($this->storage . '/app/public/translations/languages.json', json_encode([
            ['code' => 'cz', 'module' => 'web', 'name' => 'Čeština', 'active' => true, 'isBuiltIn' => true],
            ['code' => 'en', 'module' => 'web', 'name' => 'English', 'active' => true],
        ]));
        file_put_contents($this->storage . '/app/public/translations/web/en.json', '{}');
        $this->app->useStoragePath($this->storage);
        Storage::fake('public');

        $create = require app_path('Apps/Web/Database/Migrations/2026_11_20_000000_create_web_knowledge_base.php');
        $create->down();
        $create->up();
        (require app_path('Apps/Web/Database/Migrations/2026_12_03_000001_add_authorship_to_web_records.php'))->up();
    }

    /**
     * @description Removes the temporary storage.
     * @return void
     */
    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    /** @description Runs the release migration of the platform content. */
    private function migrate(): void
    {
        ob_start();
        (require app_path('Apps/Web/Database/Migrations/2026_12_08_000001_web_kb_platform_content.php'))->up();
        ob_end_clean();
    }

    /**
     * @description The shipped content is complete: 10 blocks with 4 to 6 sub-blocks, every text in
     *   cz / en / de / fr / pl within the limits of the administration, no image.
     * @input Resources/kb-content/content.json.
     * @output Holds for every block, sub-block and language.
     */
    public function test_shipped_content_is_complete(): void
    {
        $content = WebKbSystemContent::content();
        $languages = ['cz', 'en', 'de', 'fr', 'pl'];
        $check = function (array $texts, int $max) use ($languages) {
            $this->assertSame($languages, array_keys($texts));
            foreach ($texts as $text) {
                $this->assertNotSame('', trim($text));
                $this->assertLessThanOrEqual($max, mb_strlen($text));
            }
        };

        $check($content['intro']['heading'], 147);
        $check($content['intro']['text'], 4700);
        $this->assertCount(10, $content['sections']);
        foreach ($content['sections'] as $block) {
            $check($block['heading'], 147);
            $check($block['text'], 4700);
            $this->assertContains(count($block['items']), [4, 5, 6]);
            foreach ($block['items'] as $item) {
                $check($item['title'], 147);
                $check($item['text'], 2000);
            }
            $this->assertArrayNotHasKey('image', $block);
        }
    }

    /**
     * @description An untouched knowledge base is replaced by the release migration: introduction
     *   + 10 blocks with 47 sub-blocks, no image, only the texts of the web languages (cz, en).
     * @input Former content as created; the migration.
     * @output 11 rows, 47 sub-blocks, no image; the intro 'Co je součástí vašeho systému';
     *   texts with keys cz + en only.
     */
    public function test_migration_replaces_untouched_content(): void
    {
        $this->assertTrue(WebKbSystemContent::untouched());
        $this->migrate();

        $this->assertSame(11, WebKbSection::count());
        $this->assertSame(47, WebKbItem::count());
        $intro = WebKbSection::where('is_intro', true)->first();
        $this->assertSame('Co je součástí vašeho systému', $intro->heading_i18n['cz']);
        $this->assertSame(['cz', 'en'], array_keys($intro->heading_i18n));
        $this->assertSame(['cz', 'en'], array_keys(WebKbItem::first()->text_i18n));

        $this->assertFalse(WebKbSection::whereNotNull('image_path')->exists());

        $data = $this->getJson('/api/public/web/knowledge-base')->assertOk()->json('data');
        $this->assertSame('Vlastní administrace', $data[1]['heading']['cz']);
        $this->assertNull($data[1]['image']);
    }

    /**
     * @description Content edited in the administration (a saved row or an image) is kept by the
     *   migration.
     * @input A sub-block saved later; then (fresh) only an image of a block.
     * @output untouched() false; still the former 11 rows / 40 sub-blocks after the migration.
     */
    public function test_migration_keeps_edited_content(): void
    {
        DB::table('web_kb_items')->where('id', WebKbItem::min('id'))->update(['updated_at' => now()->addMinute()]);
        $this->assertFalse(WebKbSystemContent::untouched());
        $this->migrate();
        $this->assertSame([11, 40], [WebKbSection::count(), WebKbItem::count()]);

        DB::table('web_kb_items')->update(['updated_at' => DB::raw('created_at')]);
        DB::table('web_kb_sections')->where('is_intro', false)->limit(1)->update(['image_path' => 'knowledge-base/1-own.webp']);
        $this->assertFalse(WebKbSystemContent::untouched());
        $this->migrate();
        $this->assertSame(11, WebKbSection::count());
    }

    /**
     * @description The command replaces edited content after confirmation (a refusal changes
     *   nothing), deletes the images of the replaced blocks and writes the web log; --force skips
     *   the question.
     * @input Edited content with an own image file; command answered "no"; then "yes"; then --force.
     * @output No change after "no"; after "yes" 11 rows, 47 sub-blocks, the own image file deleted, a web log row
     *   by system; --force works without a question, no image left.
     */
    public function test_command_replaces_edited_content(): void
    {
        $own = 'knowledge-base/1-own.webp';
        Storage::disk('public')->put($own, 'x');
        DB::table('web_kb_sections')->where('is_intro', false)->limit(1)->update(['image_path' => $own, 'updated_at' => now()->addMinute()]);

        $this->artisan('web:kb-platform-content')
            ->expectsConfirmation('The knowledge base was edited in the administration. Replace ALL its blocks (and remove their images) with the platform content?', 'no')
            ->expectsOutput('Nothing changed.')
            ->assertSuccessful();
        $this->assertSame(11, WebKbSection::count());

        $this->artisan('web:kb-platform-content')
            ->expectsConfirmation('The knowledge base was edited in the administration. Replace ALL its blocks (and remove their images) with the platform content?', 'yes')
            ->expectsOutput('Knowledge base replaced: 10 blocks, 47 sub-blocks.')
            ->assertSuccessful();
        $this->assertSame([11, 47], [WebKbSection::count(), WebKbItem::count()]);
        Storage::disk('public')->assertMissing($own);
        $log = WebLog::where('description', 'Replaced the knowledge base with the platform content: 10 blocks')->first();
        $this->assertNotNull($log);
        $this->assertSame(['system', 'cli'], [$log->user_plain, $log->origin]);

        $this->artisan('web:kb-platform-content', ['--force' => true])->assertSuccessful();
        $this->assertSame([11, 47], [WebKbSection::count(), WebKbItem::count()]);
        $this->assertFalse(WebKbSection::whereNotNull('image_path')->exists());
    }

    /**
     * @description The release with the rewritten content replaces ALSO an edited knowledge base
     *   (decided by the owner), writes the web log and a second run gives the same result.
     * @input The former content with an edited sub-block; the migration twice.
     * @output 11 rows, 47 sub-blocks, the edited text gone, a web log row; the same after the
     *   second run.
     */
    public function test_rewrite_replaces_edited_content(): void
    {
        DB::table('web_kb_items')->where('id', WebKbItem::min('id'))
            ->update(['text_i18n' => json_encode(['cz' => 'Vlastní text správce.']), 'updated_at' => now()->addMinute()]);
        $this->assertFalse(WebKbSystemContent::untouched());

        $migration = require app_path('Apps/Web/Database/Migrations/2026_12_27_000003_web_kb_what_the_system_includes.php');
        foreach ([1, 2] as $run) {
            $migration->up();
            $this->assertSame([11, 47], [WebKbSection::count(), WebKbItem::count()]);
            $this->assertFalse(WebKbItem::where('text_i18n->cz', 'Vlastní text správce.')->exists());
            $this->assertSame($run, WebLog::where('description', 'Replaced the knowledge base with the platform content: 10 blocks')->count());
        }
    }

    /**
     * @description The texts for customers reach an installation with the former wording; content
     *   edited since then stays.
     * @input A sub-block with the former wording (untouched); then the same row saved later.
     * @output Replaced by the shipped content; the edited row kept.
     */
    public function test_customer_texts_replace_only_untouched_content(): void
    {
        $migration = require app_path('Apps/Web/Database/Migrations/2026_12_27_000004_web_kb_texts_for_customers.php');
        $former = fn () => DB::table('web_kb_items')->where('id', WebKbItem::min('id'))
            ->update(['text_i18n' => json_encode(['cz' => 'Dřívější znění.'])]);
        $kept = fn () => WebKbItem::where('text_i18n->cz', 'Dřívější znění.')->exists();

        $former();
        $migration->up();
        $this->assertFalse($kept());
        $this->assertSame([11, 47], [WebKbSection::count(), WebKbItem::count()]);

        $former();
        DB::table('web_kb_items')->where('id', WebKbItem::min('id'))->update(['updated_at' => now()->addMinute()]);
        ob_start();
        $migration->up();
        ob_end_clean();
        $this->assertTrue($kept());
    }

    /**
     * @description The facts of the texts follow the system: the price of the monitoring is the
     *   same as on the Services page.
     * @input content.json, the Czech translations of the web.
     * @output The price '300 Kč měsíčně s DPH' in both.
     */
    public function test_facts_match_the_system(): void
    {
        $plain = fn (string $text) => str_replace("\u{00A0}", ' ', $text);
        $texts = $plain(json_encode(WebKbSystemContent::content(), JSON_UNESCAPED_UNICODE));
        $web = $plain((string) file_get_contents(resource_path('translations/web/cz.json')));
        $this->assertStringContainsString('300 Kč měsíčně s DPH', $web);
        $this->assertStringContainsString('300 Kč měsíčně s DPH', $texts);
    }
}
