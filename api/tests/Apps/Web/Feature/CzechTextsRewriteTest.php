<?php

/**
 * @file CzechTextsRewriteTest.php
 * @path api/tests/Apps/Web/Feature/CzechTextsRewriteTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature test of WebTextUpdate and its migrations 2026_12_22_100000_web_czech_texts_rewrite
 *   and 2026_12_22_200000_web_prices_and_support_texts: the former default Czech texts of the FAQ, positions, references and help center get the new wording,
 *   edited texts and other languages stay, new questions are added once, and the shipped file is
 *   consistent.
 * @dependencies Tests\TestCase, the migrations that create the former content,
 *   Resources/text-updates/2026_12_22.json.
 */

namespace Tests\Apps\Web\Feature;

use App\Apps\Web\Models\WebFaqItem;
use App\Apps\Web\Models\WebJob;
use App\Apps\Web\Support\RawRequestEmailTemplate;
use App\Apps\Web\Support\WebKbSystemContent;
use App\Apps\Web\Support\WebMonitoringPrice;
use App\Apps\Web\Support\WebNetPrices;
use App\Apps\Web\Support\WebTextUpdate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class CzechTextsRewriteTest extends TestCase
{
    /** @var string Temporary storage directory of the test. */
    private string $storage;

    /**
     * @description Own empty storage and the content the create migrations fill in on a new
     *   installation (the test schema has the tables already, so they are created again).
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . '/czech-texts-' . bin2hex(random_bytes(6));
        mkdir($this->storage . '/app/public/translations/web', 0777, true);
        $this->app->useStoragePath($this->storage);

        foreach (['2026_11_11_000000_create_web_faq_and_jobs', '2026_11_12_000000_create_web_references', '2026_11_20_000000_create_web_knowledge_base'] as $name) {
            $this->migration($name)->down();
            $this->migration($name)->up();
        }
        foreach (['2026_11_13_000000_web_references_category_text', '2026_12_03_000001_add_authorship_to_web_records',
            '2026_12_21_000000_web_references_featured', '2026_12_21_100000_web_references_case_study'] as $name) {
            $this->migration($name)->up();
        }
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

    /** @description A migration of the website application by its file name. */
    private function migration(string $name): object
    {
        return require app_path("Apps/Web/Database/Migrations/{$name}.php");
    }

    /** @description Runs the tested migration. */
    private function rewrite(): void
    {
        $this->migration('2026_12_22_100000_web_czech_texts_rewrite')->up();
    }

    /** @description The shipped old and new texts. */
    private function source(): array
    {
        return json_decode((string) file_get_contents(WebTextUpdate::path('2026_12_22')), true);
    }

    /**
     * @description Untouched content gets the new wording and 4 new questions; `updated_at`
     *   stays, so the help center still counts as untouched.
     * @input Content of a new installation; the migration.
     * @output 27 + 4 questions, no former answer left, the new question last in its category;
     *   position type 'Spolupráce na IČO'; no reference feature with WCAG; untouched() true.
     */
    public function test_replaces_the_former_default_texts(): void
    {
        $this->assertSame(27, WebFaqItem::count());
        $this->rewrite();

        $this->assertSame(31, WebFaqItem::count());
        $answers = WebFaqItem::all()->map(fn ($item) => $item->answer_i18n['cz'])->all();
        $this->assertSame([], array_intersect($answers, array_column($this->source()['replace']['web_faq_items.answer_i18n'], 'old')));
        $added = WebFaqItem::where('question_i18n->cz', 'Kolik stojí provoz po spuštění?')->firstOrFail();
        $this->assertSame($added->id, WebFaqItem::where('category_id', $added->category_id)->orderByDesc('sort_order')->value('id'));

        $this->assertSame(['Spolupráce na IČO'], WebJob::all()->map(fn ($job) => $job->type_i18n['cz'])->unique()->values()->all());
        $this->assertFalse(DB::table('web_reference_features')->where('text_i18n', 'like', '%WCAG%')->exists());
        $this->assertTrue(WebKbSystemContent::untouched());
    }

    /**
     * @description Texts edited in the administration and the other languages stay; a second run
     *   changes nothing and adds no question twice.
     * @input An own Czech answer; an English text next to a former Czech one; the migration twice.
     * @output The own answer kept, the English text kept beside the new Czech one, still 31 questions
     *   and the same rows after the second run.
     */
    public function test_keeps_edited_texts_and_other_languages(): void
    {
        [$edited, $bilingual] = WebFaqItem::orderBy('id')->take(2)->get()->all();
        $edited->update(['answer_i18n' => ['cz' => 'Vlastní odpověď']]);
        $bilingual->update(['answer_i18n' => $bilingual->answer_i18n + ['en' => 'English answer']]);

        $this->rewrite();
        $this->assertSame('Vlastní odpověď', $edited->fresh()->answer_i18n['cz']);
        $this->assertSame('English answer', $bilingual->fresh()->answer_i18n['en']);
        $this->assertStringStartsWith('Od roku 2022.', $bilingual->fresh()->answer_i18n['cz']);

        $before = [DB::table('web_faq_items')->get()->all(), DB::table('web_jobs')->get()->all()];
        $this->rewrite();
        $this->assertEquals($before, [DB::table('web_faq_items')->get()->all(), DB::table('web_jobs')->get()->all()]);
    }

    /**
     * @description A new question without its category is left out and the rest still runs.
     * @input All categories of the FAQ renamed; the migration.
     * @output No question added (27), the answers still replaced.
     */
    public function test_skips_questions_without_their_category(): void
    {
        DB::table('web_faq_categories')->update(['name_i18n' => json_encode(['cz' => 'Jiná'])]);
        $this->rewrite();
        $this->assertSame(27, WebFaqItem::count());
        $this->assertSame('Česky a anglicky.', WebFaqItem::where('question_i18n->cz', 'V jakých jazycích komunikujete?')->firstOrFail()->answer_i18n['cz']);
    }

    /**
     * @description The shipped file fits the current content: the e-mail texts are the built-in defaults, and no new text is
     *   a former one (a second run could not change it again).
     * @input Resources/text-updates/2026_12_22.json, RawRequestEmailTemplate.
     * @output Holds for every pair.
     */
    public function test_shipped_file_matches_the_current_content(): void
    {
        $replace = $this->source()['replace'];
        foreach ($replace as $target => $pairs) {
            $this->assertSame([], array_intersect(array_column($pairs, 'new'), array_column($pairs, 'old')), $target);
        }

        foreach (['subject', 'title', 'intro', 'outro'] as $key) {
            $this->assertSame(RawRequestEmailTemplate::DEFAULTS[$key], $replace["web_site_settings.raw_request_email_{$key}_i18n"][0]['new']);
        }
    }

    /**
     * @description The second update continues from the first one: prices, early end and free fixes
     *   reach the FAQ.
     * @input Content of a new installation; both migrations, then the second one again.
     * @output Every text of the file replaced (7 answers), no question added; nothing on the second
     *   run.
     */
    public function test_prices_and_support_follow_the_rewrite(): void
    {
        $this->rewrite();
        $this->migration('2026_12_22_200000_web_prices_and_support_texts')->up();

        $file = json_decode((string) file_get_contents(WebTextUpdate::path('2026_12_22_prices')), true);
        $answers = WebFaqItem::all()->map(fn ($item) => $item->answer_i18n['cz'])->all();
        $new = array_column($file['replace']['web_faq_items.answer_i18n'], 'new');
        $this->assertCount(7, $new);
        $this->assertSame([], array_diff($new, $answers));
        $this->assertSame(31, count($answers));
        $this->assertSame(['replaced' => 0, 'added' => 0], WebTextUpdate::run('2026_12_22_prices'));
    }

    /**
     * @description The answer about how long we are in business no longer says the company exists
     *   since 2022.
     * @input Content after the rewrite; the migration 2026_12_23_000000_web_history_text.
     * @output The new answer of the question; nothing left for a second run.
     */
    public function test_history_answer_follows_the_rewrite(): void
    {
        $this->rewrite();
        $this->migration('2026_12_23_000000_web_history_text')->up();

        $answer = WebFaqItem::where('question_i18n->cz', 'Jak dlouho jste na trhu?')->firstOrFail()->answer_i18n['cz'];
        $this->assertStringStartsWith('Software na zakázku vyvíjíme od roku 2022.', $answer);
        $this->assertSame(['replaced' => 0, 'added' => 0], WebTextUpdate::run('2026_12_23'));
    }

    /**
     * @description The FAQ topics follow the earlier updates: all answers replaced, four questions
     *   added once, prices only incl. VAT, and an answer edited in the administration stays.
     * @input Content after the rewrite and the prices, one answer edited; the migration
     *   2026_12_24_000000_web_faq_topics, then the file again.
     * @output 6 of 7 new answers, 35 questions, the edited answer kept, no "bez DPH"; nothing left
     *   for a second run.
     */
    public function test_faq_topics_follow_the_earlier_updates(): void
    {
        $this->rewrite();
        $this->migration('2026_12_22_200000_web_prices_and_support_texts')->up();
        $edited = WebFaqItem::where('question_i18n->cz', 'Jak nahlásím chybu?')->firstOrFail();
        DB::table('web_faq_items')->where('id', $edited->id)->update(['answer_i18n' => json_encode(['cz' => 'Vlastní odpověď'])]);
        $this->migration('2026_12_24_000000_web_faq_topics')->up();

        $file = json_decode((string) file_get_contents(WebTextUpdate::path('2026_12_24')), true);
        $answers = WebFaqItem::all()->map(fn ($item) => $item->answer_i18n['cz'])->all();
        $new = array_column($file['replace']['web_faq_items.answer_i18n'], 'new');
        $this->assertCount(7, $new);
        $this->assertCount(6, array_intersect($new, $answers));
        $this->assertContains('Vlastní odpověď', $answers);
        $this->assertCount(35, $answers);
        $this->assertSame([], array_diff(array_column($file['faq_new'], 'answer'), $answers));
        $this->assertStringNotContainsString('bez DPH', implode(' ', $answers));
        $this->assertSame(['replaced' => 0, 'added' => 0], WebTextUpdate::run('2026_12_24'));
    }

    /**
     * @description The new price of the monitoring follows the earlier updates in both answers.
     * @input Content after the rewrite, the prices and the topics; the migration
     *   2026_12_27_000000_web_monitoring_price, then the file again.
     * @output Two answers with 300 Kč, none with 302,50 Kč; nothing left for a second run.
     */
    public function test_monitoring_price_follows_the_earlier_updates(): void
    {
        $this->rewrite();
        foreach (['2026_12_22_200000_web_prices_and_support_texts', '2026_12_24_000000_web_faq_topics', '2026_12_27_000000_web_monitoring_price'] as $name) {
            $this->migration($name)->up();
        }

        $answers = WebFaqItem::all()->map(fn ($item) => $item->answer_i18n['cz']);
        $this->assertCount(2, $answers->filter(fn ($text) => str_contains($text, "300\u{00a0}Kč měsíčně s")));
        $this->assertStringNotContainsString('302,50', $answers->implode(' '));
        $this->assertSame(['replaced' => 0, 'added' => 0], WebTextUpdate::run('2026_12_27'));
    }

    /**
     * @description The new price in every wording, other numbers stay.
     * @input Texts of all languages with the former price, and texts without it.
     * @output 300 incl. VAT, no amount without VAT beside it; the others unchanged.
     */
    public function test_monitoring_price_in_every_wording(): void
    {
        $gap = "\u{00a0}";
        $wordings = [
            '302,50 Kč měsíčně s DPH' => '300 Kč měsíčně s DPH',
            "302,50{$gap}Kč měsíčně s DPH (250 Kč bez DPH)" => "300{$gap}Kč měsíčně s DPH",
            '250 Kč měsíčně bez DPH (302,50 Kč s DPH)' => '300 Kč měsíčně s DPH',
            'Údržba za 250 Kč měsíčně (302,50 Kč s DPH). Dál 250 Kč.' => 'Údržba za 300 Kč měsíčně s DPH. Dál 250 Kč.',
            'CZK 250 per month excl. VAT (CZK 302.50 incl. VAT)' => 'CZK 300 per month incl. VAT',
            '250 CZK pro Monat ohne MwSt. (302,50 CZK inkl. MwSt.)' => '300 CZK pro Monat inkl. MwSt.',
            '250 CZK par mois HT (302,50 CZK TTC)' => '300 CZK par mois TTC',
            '250 CZK miesięcznie netto (302,50 CZK brutto)' => '300 CZK miesięcznie brutto',
            'Cena 1 302,50 Kč a 250 Kč bez DPH' => 'Cena 1 302,50 Kč a 250 Kč bez DPH',
            '302,505' => '302,505',
        ];
        foreach ($wordings as $old => $new) {
            $this->assertSame($new, WebMonitoringPrice::text((string) $old));
        }
    }

    /**
     * @description The price changes also in the texts edited in the administration - in the
     *   translations and in the FAQ, in all languages; the rest of the texts stays.
     * @input An edited text of the web, an edited note, an edited answer in Czech and English.
     * @output 300 everywhere, the note without VAT left out; a second run changes nothing.
     */
    public function test_monitoring_price_replaces_edited_texts(): void
    {
        $path = $this->storage . '/app/public/translations/web/cz.json';
        $texts = fn (string $price, array $fact) => ['services' => ['more' => ['care' => ['text' => 'Volitelná služba', 'price' => $price]], 'facts' => [$fact]]];
        File::put($path, json_encode($texts('302,50 Kč měsíčně s DPH', ['label' => 'Cena', 'value' => '302,50 Kč s DPH', 'note' => '250 Kč bez DPH']), JSON_UNESCAPED_UNICODE));
        $item = WebFaqItem::firstOrFail();
        DB::table('web_faq_items')->where('id', $item->id)->update(['answer_i18n' => json_encode(['cz' => 'Moje odpověď za 302,50 Kč', 'en' => 'Mine for CZK 302.50'])]);

        $this->assertSame(1, WebMonitoringPrice::run()['files']);

        $this->assertSame($texts('300 Kč měsíčně s DPH', ['label' => 'Cena', 'value' => '300 Kč s DPH']), json_decode(File::get($path), true));
        $this->assertSame(['cz' => 'Moje odpověď za 300 Kč', 'en' => 'Mine for CZK 300'], $item->fresh()->answer_i18n);
        $this->assertSame(['files' => 0, 'rows' => 0], WebMonitoringPrice::run());
    }

    /**
     * @description The Services page keeps only prices incl. VAT, also in edited texts; other pages and
     *   prices without a counterpart incl. VAT stay.
     * @input An edited Services page with both amounts, a price only without VAT, a note about the time, the home page.
     * @output Only the amounts incl. VAT on Services; the rest unchanged; a second run changes nothing. The
     *   shipped texts already have the same form.
     */
    public function test_services_show_prices_only_with_vat(): void
    {
        $path = $this->storage . '/app/public/translations/web/cz.json';
        $home = ['a2' => 'Web 9 999 Kč bez DPH (12 099 Kč s DPH)'];
        File::put($path, json_encode(['home' => $home, 'services' => [
            'text' => "Začíná na 4\u{00a0}999 Kč bez DPH (6\u{00a0}049 Kč s DPH). Server 1 200 Kč ročně bez DPH (1 452 Kč s DPH).",
            'only' => 'Hodina 500 Kč bez DPH',
            'facts' => [['label' => 'Cena', 'value' => 'od 24 200 Kč s DPH', 'note' => '20 000 Kč bez DPH'], ['label' => 'Doba', 'value' => '1 týden', 'note' => 'podle rozsahu']],
        ]]));

        $this->assertSame(1, WebNetPrices::run());

        $this->assertSame(['home' => $home, 'services' => [
            'text' => "Začíná na 6\u{00a0}049 Kč s DPH. Server 1 452 Kč ročně s DPH.",
            'only' => 'Hodina 500 Kč bez DPH',
            'facts' => [['label' => 'Cena', 'value' => 'od 24 200 Kč s DPH'], ['label' => 'Doba', 'value' => '1 týden', 'note' => 'podle rozsahu']],
        ]], json_decode(File::get($path), true));
        $this->assertSame('CZK 12,099 incl. VAT', WebNetPrices::text('CZK 9,999 excl. VAT (CZK 12,099 incl. VAT)'));
        $this->assertSame(0, WebNetPrices::run());

        foreach (File::glob(base_path('resources/translations/web/*.json')) as $file) {
            $services = json_encode(json_decode(File::get($file), true)['services'], JSON_UNESCAPED_UNICODE);
            $this->assertDoesNotMatchRegularExpression('/bez DPH|excl\. VAT|ohne MwSt|netto|4[., ]?999/u', $services, basename($file));
        }
    }

    /**
     * @description A missing file stops the migration instead of silently doing nothing.
     * @input WebTextUpdate::run('missing').
     * @output RuntimeException.
     */
    public function test_missing_file_is_an_error(): void
    {
        $this->expectException(\RuntimeException::class);
        WebTextUpdate::run('missing');
    }
}
