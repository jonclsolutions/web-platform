<?php
/**
 * @file SurveysApp.php
 * @path app/Apps/Surveys/SurveysApp.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manifest of JS Dotazníky (surveys like a form builder: sections, questions of nine
 *   types, choices with "Other…", jumps between the sections by an answer, a closing date; the
 *   anonymous responses with their table, charts and CSV) - everything the core needs to know about
 *   it. Registered in config/apps.php.
 * @note The public pages are a module of their own next to the web (like the reservations) and never
 *   depend on the web: `/survey/{slug}` for a public survey, `/survey/link/{token}` for any, and
 *   `/survey/embed/…` for the pages of the site (Vložené prvky). Their own translation module
 *   `surveys` (texts of the pages, languages chosen from the central catalog - Texty dotazníků);
 *   the texts of every survey per language (export / import of one language as JSON).
 * @note A published survey never changes its questions (the answers keep their meaning) - it can
 *   be duplicated into a new draft.
 * @dependencies AppManifest; SurveysBaseDataSeeder, DemoSurveysDataCommand, SurveyLog, SurveySetting, CheckSurveysActive,
 *   Survey, SurveySection, SurveyQuestion, SurveyOption, SurveysRetentionSource, I18nText.
 */

namespace App\Apps\Surveys;

use App\Apps\Surveys\Console\DemoSurveysDataCommand;
use App\Apps\Surveys\Database\Seeders\SurveysBaseDataSeeder;
use App\Apps\Surveys\Http\Middleware\CheckSurveysActive;
use App\Apps\Surveys\Models\Survey;
use App\Apps\Surveys\Models\SurveyLog;
use App\Apps\Surveys\Models\SurveyOption;
use App\Apps\Surveys\Models\SurveyQuestion;
use App\Apps\Surveys\Models\SurveySection;
use App\Apps\Surveys\Models\SurveySetting;
use App\Apps\Surveys\Services\SurveysRetentionSource;
use App\Apps\Surveys\Support\SurveysLanguage;
use App\Support\Apps\AppAvailability;
use App\Support\Apps\AppManifest;
use App\Support\I18n\I18nText;

final class SurveysApp extends AppManifest
{
    /** @description See AppManifest::id(). */
    public function id(): string
    {
        return 'surveys';
    }

    /** @description See AppManifest::tabPermission(). */
    public function tabPermission(): string
    {
        return 'view-surveys';
    }

    /** @description See AppManifest::logModel(). */
    public function logModel(): string
    {
        return SurveyLog::class;
    }

    /** @description See AppManifest::middlewareAliases() - `surveys.active` = the public part is not in maintenance. */
    public function middlewareAliases(): array
    {
        return ['surveys.active' => CheckSurveysActive::class];
    }

    /** @description See AppManifest::baseDataSeeders(). */
    public function baseDataSeeders(): array
    {
        return [SurveysBaseDataSeeder::class];
    }

    /** @description See AppManifest::commands() - the demo data for a visual check (local installation only). */
    public function commands(): array
    {
        return [DemoSurveysDataCommand::class];
    }

    /** @description See AppManifest::availabilityModels() - the maintenance switch of the application. */
    public function availabilityModels(): array
    {
        return [SurveySetting::class];
    }

    /** @description See AppManifest::availability() - the switch of the public survey pages (surveys/maintenance). */
    public function availability(): AppAvailability
    {
        $settings = SurveySetting::query()->first();

        return new AppAvailability((bool) ($settings->is_surveys_active ?? true), $settings?->maintenance_message);
    }

    /** @description See AppManifest::translationPermission() - the public texts and languages (Texty dotazníků). */
    public function translationPermission(): ?string
    {
        return 'surveys-settings-update';
    }

    /** @description See AppManifest::retentionSources() - the responses. */
    public function retentionSources(): array
    {
        return [SurveysRetentionSource::class];
    }

    /**
     * @description See AppManifest::contentMissing() - the texts of the open surveys (published,
     *   not closed) missing in the language: the title and the texts of the questions and choices
     *   (a respondent of that language would read Czech there).
     * @return array<string, int>
     */
    public function contentMissing(string $code): array
    {
        $code = strtolower($code);
        if ($code === SurveysLanguage::PRIMARY) {
            return [];
        }
        $missing = 0;
        $has = fn ($texts) => is_string(((array) $texts)[$code] ?? null) && trim(((array) $texts)[$code]) !== '';
        $filled = fn ($texts) => is_string(((array) $texts)[SurveysLanguage::PRIMARY] ?? null) && trim(((array) $texts)[SurveysLanguage::PRIMARY]) !== '';
        $surveys = Survey::with('sections.questions.options')->where('status', Survey::STATUS_PUBLISHED)->get()->filter->isOpen();
        foreach ($surveys as $survey) {
            $texts = [$survey->title_i18n, $survey->description_i18n, $survey->thank_you_i18n];
            foreach ($survey->sections as $section) {
                array_push($texts, $section->title_i18n, $section->description_i18n);
                foreach ($section->questions as $question) {
                    array_push($texts, $question->title_i18n, $question->help_i18n, $question->scale_min_label_i18n, $question->scale_max_label_i18n);
                    foreach ($question->options as $option) {
                        $texts[] = $option->label_i18n;
                    }
                }
            }
            foreach ($texts as $text) {
                if ($filled($text) && !$has($text)) {
                    $missing++;
                }
            }
        }

        return array_filter(['surveys_questions' => $missing]);
    }

    /**
     * @description See AppManifest::languageDeleted() - the texts of every survey in the language
     *   (the page titles are removed by the core).
     */
    public function languageDeleted(string $code): void
    {
        foreach (Survey::query()->get() as $survey) {
            I18nText::forget($survey, array_keys(Survey::TEXTS), $code);
        }
        foreach (SurveySection::query()->get() as $section) {
            I18nText::forget($section, array_keys(SurveySection::TEXTS), $code);
        }
        foreach (SurveyQuestion::query()->get() as $question) {
            I18nText::forget($question, array_keys(SurveyQuestion::TEXTS), $code);
        }
        foreach (SurveyOption::query()->get() as $option) {
            I18nText::forget($option, array_keys(SurveyOption::TEXTS), $code);
        }
    }

    /**
     * @description See AppManifest::hiddenTextKeys() - the copyright line of the footer switched
     *   off is not counted as missing.
     * @return array<int, string>
     */
    public function hiddenTextKeys(): array
    {
        $settings = SurveySetting::query()->first();

        return $settings && !$settings->show_footer_copyright ? ['footer.copyright_text'] : [];
    }

    /**
     * @description See AppManifest::sitemapPaths() - the list of the open public surveys, the
     *   privacy policy of the survey pages and every open PUBLIC survey. A link-only survey never (its address is a secret).
     * @return array<int, string>
     */
    public function sitemapPaths(): array
    {
        $surveys = Survey::query()->where('visibility', Survey::VISIBILITY_PUBLIC)->where('status', Survey::STATUS_PUBLISHED)
            ->orderBy('slug')->get(['id', 'slug', 'status', 'closes_at'])->filter->isOpen()
            ->map(fn (Survey $survey) => '/survey/' . rawurlencode($survey->slug));

        return array_values(array_merge(['/survey', '/survey/privacy-policy'], $surveys->all()));
    }

    /**
     * @description See AppManifest::robotsDisallowed() - the secret link of a survey, the pages
     *   for embedding and the preview of the administration in every language.
     * @return array<int, string>
     */
    public function robotsDisallowed(): array
    {
        return ['/*/survey/link/', '/*/survey/embed', '/*/survey/preview'];
    }

    /**
     * @description See AppManifest::embeds() - every published or closed survey for the pages of
     *   the site (`/survey/embed/…` - no header / footer, the height reported; a closed one tells
     *   so). A public survey by its slug, a link-only one by its secret link (embedding it puts the
     *   link into the page). Keyed by the id (the address may change); named by its title.
     * @return array<int, array{key: string, label_i18n: array<string, string>, path: string}>
     */
    public function embeds(): array
    {
        $prefix = ['cz' => 'Dotazník – ', 'en' => 'Survey – '];
        $items = [];
        $surveys = Survey::query()->where('status', '!=', Survey::STATUS_DRAFT)->orderBy('id')
            ->get(['id', 'slug', 'link_token', 'visibility', 'title', 'title_i18n']);
        foreach ($surveys as $survey) {
            $titles = array_filter((array) $survey->title_i18n, fn ($title) => is_string($title) && $title !== '') + ['cz' => (string) $survey->title];
            $labels = [];
            foreach ($titles as $code => $title) {
                $labels[$code] = ($prefix[$code] ?? '') . $title;
            }
            $items[] = [
                'key' => "surveys.survey.{$survey->id}",
                'label_i18n' => $labels,
                'path' => $survey->visibility === Survey::VISIBILITY_PUBLIC
                    ? '/survey/embed/' . $survey->slug
                    : '/survey/embed/link/' . $survey->link_token,
            ];
        }

        return $items;
    }

    /**
     * @description See AppManifest::sensitivePermissions() - the log (IP addresses of the
     *   administrators) and the responses (what the respondents typed).
     * @return array<int, string>
     */
    public function sensitivePermissions(): array
    {
        return ['surveys-view-logs', 'surveys-results-view'];
    }
}
