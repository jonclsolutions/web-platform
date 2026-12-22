<?php

/**
 * @file DemoSurveysDataCommand.php
 * @path app/Apps/Surveys/Console/DemoSurveysDataCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Demo data of JS Dotazníky for a visual check on a LOCAL installation
 *   (`php artisan demo:surveys`): three demo surveys with every type of question -
 *   - "Spokojenost se spoluprací" (published, Czech and English, a jump by the first answer to the
 *     end, a scale, checkboxes with "Other…", a number, a date, a paragraph, an e-mail) with its
 *     responses over the period, more of them lately;
 *   - "Zpětná vazba k webináři" (closed a few days ago, a drop-down, a scale 0-10) with its
 *     responses until the closing;
 *   - "Průzkum zájmu o nové funkce" (a draft without responses, to try the editor);
 *   and the log of the surveys (created, published, closed, exported). The rules of
 *   DemoDataCommand apply (local only, invented answers, e-mails only of example.com); the demo
 *   surveys have the secret link only, so the public pages and the sitemap offer nothing new. The
 *   marks: the Czech title of a demo survey starts with "[demo] " (its sections, questions and
 *   responses go with it), so do the descriptions of the log rows.
 * @usage php artisan demo:surveys [--days=180] [--remove]
 * @dependencies DemoDataCommand, Survey, SurveyResponse, SurveyAnswer, SurveyLog, SurveyStructure,
 *   SurveyFlow (every demo response passes the checks of a real one).
 */

namespace App\Apps\Surveys\Console;

use App\Apps\Surveys\Models\Survey;
use App\Apps\Surveys\Models\SurveyAnswer;
use App\Apps\Surveys\Models\SurveyLog;
use App\Apps\Surveys\Models\SurveyQuestion;
use App\Apps\Surveys\Models\SurveyResponse;
use App\Apps\Surveys\Support\SurveyFlow;
use App\Apps\Surveys\Support\SurveyStructure;
use App\Console\Commands\Demo\DemoDataCommand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class DemoSurveysDataCommand extends DemoDataCommand
{
    /** @var string */
    protected $signature = 'demo:surveys
        {--days=180 : How many days back the data reach (7-365)}
        {--remove : Only delete the demo data, write nothing}';

    /** @var string */
    protected $description = 'Fill the surveys with demo data for a visual check (local installation only)';

    /** @description Invented answers of the paragraph "what to improve". */
    private const IMPROVE = [
        'Rychlejší odpovědi na podporu.', 'Víc grafů na nástěnce.', 'Mobilní aplikaci pro objednávky.',
        'Nic, vše funguje, jak má.', 'Export do účetnictví.', 'Přehlednější fakturaci.', 'Možnost nastavit vlastní barvy.',
    ];

    /** @description Invented own texts of "Other…". */
    private const OTHER = ['Fakturace', 'Interní wiki', 'Docházka', 'Newsletter'];

    /** @description Days before today the webinar survey was closed. */
    private const CLOSED_DAYS_AGO = 5;

    /** @description See DemoDataCommand::removeDemo(). */
    protected function removeDemo(): int
    {
        $surveys = Survey::query()->where('title', 'like', self::DEMO_MARK . '%')->pluck('id');
        $responses = SurveyResponse::query()->whereIn('survey_id', $surveys)->pluck('id');
        $count = 0;
        foreach ($responses->chunk(self::CHUNK) as $chunk) {
            SurveyAnswer::query()->whereIn('response_id', $chunk)->delete();
            $count += SurveyResponse::query()->whereIn('id', $chunk)->delete();
        }
        // sections, questions and choices go by the foreign keys
        foreach (Survey::query()->whereIn('id', $surveys)->get() as $survey) {
            $survey->delete();
            $count++;
        }

        return $count + SurveyLog::query()->where('description', 'like', self::DEMO_MARK . '%')->delete();
    }

    /** @description See DemoDataCommand::writeDemo(). */
    protected function writeDemo(int $days): string
    {
        $authors = $this->authors() ?: ['system'];
        $logs = [];
        $start = now()->subDays($days)->startOfDay();

        $satisfaction = $this->survey('Spokojenost se spoluprací', 'Satisfaction with our cooperation',
            'Pět minut, které nám pomohou zlepšit služby. Odpovědi jsou anonymní.', 'Five minutes that help us improve our services. The answers are anonymous.',
            'Děkujeme, vaše odpovědi jsme přijali!', 'Thank you, we have received your answers!', $this->satisfactionSections());
        $this->publish($satisfaction, $start->copy()->addHours(10));
        $logs[] = $this->logRow('Survey', 'survey_created', "Survey \"{$satisfaction->title}\" was created", $start->copy()->addHours(9), $this->pick($authors));
        $logs[] = $this->logRow('Survey', 'survey_published', "Survey \"{$satisfaction->title}\" was published", $start->copy()->addHours(10), $this->pick($authors));

        $webinarStart = now()->subDays(min($days, 40))->startOfDay();
        $closedAt = now()->subDays(self::CLOSED_DAYS_AGO)->setTime(18, 0);
        $webinar = $this->survey('Zpětná vazba k webináři', 'Webinar feedback',
            'Jak se vám líbil webinář o e-shopu?', 'How did you like the webinar about the e-shop?',
            'Díky za zpětnou vazbu!', 'Thanks for the feedback!', $this->webinarSections());
        $this->publish($webinar, $webinarStart->copy()->addHours(11));
        $webinar->forceFill(['status' => Survey::STATUS_CLOSED, 'closed_at' => $closedAt->copy()->utc()])->save();
        $logs[] = $this->logRow('Survey', 'survey_published', "Survey \"{$webinar->title}\" was published", $webinarStart->copy()->addHours(11), $this->pick($authors));
        $logs[] = $this->logRow('Survey', 'survey_closed', "Survey \"{$webinar->title}\" was closed", $closedAt, $this->pick($authors));

        $draft = $this->survey('Průzkum zájmu o nové funkce', 'New features survey',
            'Které novinky byste uvítali nejvíc?', 'Which new features would you welcome most?', '', '', $this->draftSections());
        $logs[] = $this->logRow('Survey', 'survey_created', "Survey \"{$draft->title}\" was created", $this->past(now()->subHours(26)), $this->pick($authors));

        $responses = 0;
        $this->dayLoop($days, function (Carbon $day, bool $weekend, float $growth, int $back) use ($satisfaction, $webinar, $webinarStart, $closedAt, $authors, &$responses, &$logs) {
            for ($i = 0, $n = (int) round(($weekend ? 0.6 : 1.6) * $growth) + mt_rand(0, 1); $i < $n; $i++) {
                $responses += $this->respond($satisfaction, $this->past($this->moment($day, 420, 1320)), fn (Collection $q) => $this->satisfactionAnswers($q));
            }
            if ($day->gte($webinarStart) && $day->lt($closedAt)) {
                // most of the webinar feedback came right after it, then less and less
                $n = max(0, 6 - (int) floor(abs($webinarStart->diffInDays($day)) / 4)) + mt_rand(0, 1);
                for ($i = 0; $i < $n; $i++) {
                    $at = $this->moment($day, 600, 1320);
                    if ($at->lt($closedAt)) {
                        $responses += $this->respond($webinar, $at, fn (Collection $q) => $this->webinarAnswers($q));
                    }
                }
            }
            if ($back % 30 === 7) {
                $logs[] = $this->logRow('Survey', 'responses_exported', "Responses of the survey \"{$satisfaction->title}\" were exported to CSV", $this->moment($day), $this->pick($authors));
            }
        });

        return sprintf('3 surveys, %d responses, %d log rows', $responses,
            $this->insertRows(SurveyLog::class, array_values(array_filter($logs, fn (array $row) => $row['created_at'] <= now()))));
    }

    /**
     * @description A demo survey with its structure (a draft, secret link only).
     * @param string $cz Czech title (the mark is added).
     * @param string $en English title.
     * @param string $czIntro Czech introduction.
     * @param string $enIntro English introduction.
     * @param string $czThanks Czech thank-you message.
     * @param string $enThanks English thank-you message.
     * @param array<int, array<string, mixed>> $sections Structure (SurveyStructure::save shape).
     * @return Survey
     */
    private function survey(string $cz, string $en, string $czIntro, string $enIntro, string $czThanks, string $enThanks, array $sections): Survey
    {
        $texts = fn (string $czText, string $enText) => array_filter(['cz' => $czText, 'en' => $enText]);
        $survey = Survey::create([
            'slug' => 'demo-' . Str::slug($cz) . '-' . Str::lower(Str::random(5)),
            'status' => Survey::STATUS_DRAFT,
            'visibility' => Survey::VISIBILITY_LINK,
            'title_i18n' => ['cz' => self::DEMO_MARK . $cz, 'en' => self::DEMO_MARK . $en],
            'description_i18n' => $texts($czIntro, $enIntro),
            'thank_you_i18n' => $texts($czThanks, $enThanks),
        ]);
        SurveyStructure::save($survey, $sections);

        return $survey->fresh(['sections.questions.options']);
    }

    /**
     * @description Publishes a demo survey at a moment of the past.
     * @param Survey $survey
     * @param Carbon $at
     * @return void
     */
    private function publish(Survey $survey, Carbon $at): void
    {
        $survey->forceFill(['status' => Survey::STATUS_PUBLISHED, 'published_at' => $at->copy()->utc()])->save();
        $survey->forceFill(['created_at' => $at->copy()->subHour()->utc()])->saveQuietly();
    }

    /**
     * @description One response: the answers of the generator checked like a real response
     *   (SurveyFlow - jumps, types), stored with its moment.
     * @param Survey $survey
     * @param Carbon $at Moment of the response.
     * @param callable(Collection<int, SurveyQuestion>): array{0: array, 1: array} $answers Generator
     *   of [answers, other texts] by the questions in their order.
     * @return int 1
     */
    private function respond(Survey $survey, Carbon $at, callable $answers): int
    {
        $questions = $survey->sections->flatMap(fn ($section) => $section->questions)->values();
        [$values, $other] = $answers($questions);
        $stored = SurveyFlow::check($survey, $values, $other);
        $id = SurveyResponse::query()->insertGetId([
            'survey_id' => $survey->id,
            'lang' => mt_rand(0, 99) < 85 ? 'cz' : 'en',
            'duration_seconds' => mt_rand(35, 540),
            'created_at' => $at->copy()->utc(),
            'updated_at' => $at->copy()->utc(),
        ]);
        SurveyAnswer::query()->insert(array_map(fn (array $answer) => [
            'response_id' => $id,
            'question_id' => $answer['question_id'],
            'value' => json_encode($answer['value'], JSON_UNESCAPED_UNICODE),
            'other_text' => $answer['other_text'],
        ], $stored));

        return 1;
    }

    /**
     * @description A text of both languages.
     * @param string $cz
     * @param string $en
     * @return array<string, string>
     */
    private function t(string $cz, string $en): array
    {
        return ['cz' => $cz, 'en' => $en];
    }

    /**
     * @description A choice of both languages.
     * @param string $cz
     * @param string $en
     * @param string|null $goTo Jump (null, 'end' or a key of a section).
     * @return array<string, mixed>
     */
    private function choiceOf(string $cz, string $en, ?string $goTo = null): array
    {
        return ['label_i18n' => $this->t($cz, $en), 'go_to' => $goTo];
    }

    /** @return array<int, array<string, mixed>> The structure of the satisfaction survey. */
    private function satisfactionSections(): array
    {
        return [
            ['key' => 'a', 'title_i18n' => $this->t('O spolupráci', 'About the cooperation'), 'next' => null, 'questions' => [
                ['type' => 'single', 'is_required' => true, 'title_i18n' => $this->t('Využíváte některou z našich aplikací?', 'Do you use any of our applications?'),
                    'help_i18n' => $this->t('Když ne, dotazník tím skončí.', 'If not, the survey ends here.'), 'options' => [
                        $this->choiceOf('Ano', 'Yes'), $this->choiceOf('Ne', 'No', SurveyStructure::END)]],
                ['type' => 'scale', 'title_i18n' => $this->t('Jak jste se spoluprací celkově spokojeni?', 'How satisfied are you overall?'),
                    'scale_min' => 1, 'scale_max' => 5, 'scale_min_label_i18n' => $this->t('Nespokojen', 'Unsatisfied'),
                    'scale_max_label_i18n' => $this->t('Velmi spokojen', 'Very satisfied'), 'options' => []],
            ]],
            ['key' => 'b', 'title_i18n' => $this->t('Aplikace', 'Applications'), 'next' => null, 'questions' => [
                ['type' => 'multiple', 'allow_other' => true, 'title_i18n' => $this->t('Které aplikace používáte?', 'Which applications do you use?'), 'options' => [
                    $this->choiceOf('E-shop', 'E-shop'), $this->choiceOf('Rezervace', 'Reservations'),
                    $this->choiceOf('Projektový portál', 'Project portal'), $this->choiceOf('Webové stránky', 'Website')]],
                ['type' => 'number', 'title_i18n' => $this->t('Kolik lidí ve firmě s nimi pracuje?', 'How many people in your company work with them?'), 'options' => []],
                ['type' => 'date', 'title_i18n' => $this->t('Od kdy je používáte?', 'Since when do you use them?'), 'options' => []],
            ]],
            ['key' => 'c', 'title_i18n' => $this->t('Na závěr', 'Finally'), 'next' => SurveyStructure::END, 'questions' => [
                ['type' => 'select', 'title_i18n' => $this->t('Doporučili byste nás?', 'Would you recommend us?'), 'options' => [
                    $this->choiceOf('Určitě ano', 'Definitely'), $this->choiceOf('Spíš ano', 'Probably'),
                    $this->choiceOf('Spíš ne', 'Probably not'), $this->choiceOf('Určitě ne', 'Definitely not')]],
                ['type' => 'long_text', 'title_i18n' => $this->t('Co bychom měli zlepšit?', 'What should we improve?'), 'options' => []],
                ['type' => 'email', 'title_i18n' => $this->t('E-mail, pokud chcete odpověď (nepovinné)', 'E-mail if you want a reply (optional)'), 'options' => []],
            ]],
        ];
    }

    /** @return array<int, array<string, mixed>> The structure of the webinar survey. */
    private function webinarSections(): array
    {
        return [
            ['key' => 'a', 'title_i18n' => [], 'next' => SurveyStructure::END, 'questions' => [
                ['type' => 'scale', 'is_required' => true, 'title_i18n' => $this->t('Jak hodnotíte webinář?', 'How do you rate the webinar?'),
                    'scale_min' => 0, 'scale_max' => 10, 'scale_min_label_i18n' => $this->t('Ztráta času', 'A waste of time'),
                    'scale_max_label_i18n' => $this->t('Výborný', 'Excellent'), 'options' => []],
                ['type' => 'select', 'title_i18n' => $this->t('Odkud jste se o webináři dozvěděli?', 'Where did you hear about the webinar?'), 'options' => [
                    $this->choiceOf('Newsletter', 'Newsletter'), $this->choiceOf('Sociální sítě', 'Social media'),
                    $this->choiceOf('Od kolegy', 'From a colleague'), $this->choiceOf('Web', 'Website')]],
                ['type' => 'short_text', 'title_i18n' => $this->t('Jaké téma příště?', 'Which topic next time?'), 'options' => []],
            ]],
        ];
    }

    /** @return array<int, array<string, mixed>> The structure of the draft. */
    private function draftSections(): array
    {
        return [
            ['key' => 'a', 'title_i18n' => [], 'next' => null, 'questions' => [
                ['type' => 'multiple', 'is_required' => true, 'allow_other' => true, 'title_i18n' => $this->t('Které novinky byste uvítali?', 'Which features would you welcome?'), 'options' => [
                    $this->choiceOf('Mobilní aplikace', 'Mobile app'), $this->choiceOf('Napojení na účetnictví', 'Accounting integration'),
                    $this->choiceOf('Věrnostní program', 'Loyalty programme')]],
                ['type' => 'long_text', 'title_i18n' => $this->t('Co dalšího by vám pomohlo?', 'What else would help you?'), 'options' => []],
            ]],
        ];
    }

    /**
     * @description Answers of a satisfaction response: about a fifth answers "Ne" (the end); the
     *   others mostly satisfied, use the e-shop most, some write what to improve, a few leave an
     *   e-mail.
     * @param Collection<int, SurveyQuestion> $q Questions in their order.
     * @return array{0: array<int, mixed>, 1: array<int, string>}
     */
    private function satisfactionAnswers(Collection $q): array
    {
        $option = fn (int $question, int $index) => $q[$question]->options[$index]->id;
        if (mt_rand(0, 99) < 18) {
            return [[$q[0]->id => $option(0, 1)], []];
        }
        $answers = [$q[0]->id => $option(0, 0), $q[1]->id => $this->pick([5, 5, 5, 4, 4, 4, 4, 3, 3, 2])];
        $apps = array_values(array_filter([
            mt_rand(0, 99) < 75 ? $option(2, 0) : null, mt_rand(0, 99) < 40 ? $option(2, 1) : null,
            mt_rand(0, 99) < 30 ? $option(2, 2) : null, mt_rand(0, 99) < 55 ? $option(2, 3) : null,
        ])) ?: [$option(2, 0)];
        $other = [];
        if (mt_rand(0, 99) < 12) {
            $apps[] = SurveyFlow::OTHER;
            $other[$q[2]->id] = $this->pick(self::OTHER);
        }
        $answers[$q[2]->id] = $apps;
        if (mt_rand(0, 99) < 80) {
            $answers[$q[3]->id] = $this->pick([1, 2, 3, 4, 5, 8, 12, 15, 25, 40]);
        }
        if (mt_rand(0, 99) < 60) {
            $answers[$q[4]->id] = now()->subDays(mt_rand(60, 900))->format('Y-m-d');
        }
        $answers[$q[5]->id] = $option(5, $this->pick([0, 0, 0, 1, 1, 1, 2, 3]));
        if (mt_rand(0, 99) < 45) {
            $answers[$q[6]->id] = $this->pick(self::IMPROVE);
        }
        if (mt_rand(0, 99) < 15) {
            $answers[$q[7]->id] = 'respondent' . mt_rand(1, 999) . '@' . self::DEMO_DOMAIN;
        }

        return [$answers, $other];
    }

    /**
     * @description Answers of a webinar response.
     * @param Collection<int, SurveyQuestion> $q Questions in their order.
     * @return array{0: array<int, mixed>, 1: array<int, string>}
     */
    private function webinarAnswers(Collection $q): array
    {
        $answers = [$q[0]->id => $this->pick([10, 9, 9, 8, 8, 8, 7, 7, 6, 5, 3])];
        if (mt_rand(0, 99) < 85) {
            $answers[$q[1]->id] = $q[1]->options[$this->pick([0, 0, 0, 1, 1, 2, 3])]->id;
        }
        if (mt_rand(0, 99) < 35) {
            $answers[$q[2]->id] = $this->pick(['Platební brány', 'SEO pro e-shop', 'Automatizace e-mailů', 'Sklad a zásoby']);
        }

        return [$answers, []];
    }
}
