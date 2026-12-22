<?php
/**
 * @file SurveyTexts.php
 * @path app/Apps/Surveys/Support/SurveyTexts.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The texts of a survey in ONE language as a JSON file - for translating: the
 *   administration exports the Czech texts, translates the file (by hand or with a tool) and imports
 *   it into another language. The file keeps the ids of the sections, questions and choices, so the
 *   import puts every text to its place; the structure itself never changes.
 * @note Format (version 1): { "format": "js-survey-texts", "version": 1, "survey": <id>, "lang": "cz",
 *   "title", "description", "thank_you", "sections": [{ "id", "title", "description", "questions":
 *   [{ "id", "title", "help", "scale_min_label", "scale_max_label", "options": [{ "id", "label" }] }] }] }
 *   A missing key keeps the text; an empty one removes it; an id the survey does not have refuses
 *   the whole import (another survey, or a version from before a change).
 * @dependencies Survey, SurveySection, SurveyQuestion, SurveyOption, I18nText.
 */

namespace App\Apps\Surveys\Support;

use App\Apps\Surveys\Models\Survey;
use App\Apps\Surveys\Models\SurveyOption;
use App\Apps\Surveys\Models\SurveyQuestion;
use App\Apps\Surveys\Models\SurveySection;
use App\Support\I18n\I18nText;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SurveyTexts
{
    public const FORMAT = 'js-survey-texts';
    public const VERSION = 1;

    /**
     * @description The texts of a language as the file (empty texts as '').
     * @param Survey $survey
     * @param string $lang Language code.
     * @return array<string, mixed>
     */
    public static function export(Survey $survey, string $lang): array
    {
        $survey->loadMissing('sections.questions.options');
        $t = fn ($texts) => is_string(((array) ($texts ?? []))[$lang] ?? null) ? ((array) $texts)[$lang] : '';

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'survey' => $survey->id,
            'lang' => $lang,
            'title' => $t($survey->title_i18n),
            'description' => $t($survey->description_i18n),
            'thank_you' => $t($survey->thank_you_i18n),
            'sections' => $survey->sections->map(fn (SurveySection $section) => [
                'id' => $section->id,
                'title' => $t($section->title_i18n),
                'description' => $t($section->description_i18n),
                'questions' => $section->questions->map(function (SurveyQuestion $question) use ($t) {
                    $row = ['id' => $question->id, 'title' => $t($question->title_i18n), 'help' => $t($question->help_i18n)];
                    if ($question->type === SurveyQuestion::TYPE_SCALE) {
                        $row['scale_min_label'] = $t($question->scale_min_label_i18n);
                        $row['scale_max_label'] = $t($question->scale_max_label_i18n);
                    }
                    if ($question->hasChoices()) {
                        $row['options'] = $question->options->map(fn (SurveyOption $option) => ['id' => $option->id, 'label' => $t($option->label_i18n)])->values()->all();
                    }

                    return $row;
                })->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * @description Writes the texts of the file into a language of a draft.
     * @param Survey $survey A draft.
     * @param string $lang Language code (a language of the surveys).
     * @param array<string, mixed> $file The decoded file.
     * @return int Number of texts written.
     * @throws ValidationException `file` => the problem (format, an unknown id).
     */
    public static function import(Survey $survey, string $lang, array $file): int
    {
        if (($file['format'] ?? null) !== self::FORMAT || (int) ($file['version'] ?? 0) !== self::VERSION || !is_array($file['sections'] ?? null)) {
            throw ValidationException::withMessages(['file' => ['This is not a file of the texts of a survey.']]);
        }
        $survey->loadMissing('sections.questions.options');
        $sections = $survey->sections->keyBy('id');
        $questions = $survey->sections->flatMap(fn (SurveySection $section) => $section->questions)->keyBy('id');
        $options = $questions->flatMap(fn (SurveyQuestion $question) => $question->options)->keyBy('id');
        $unknown = fn () => throw ValidationException::withMessages(['file' => ['The file belongs to another survey or to an older version of it.']]);

        $count = 0;
        $put = function ($record, string $column, array $row, string $key, int $max, bool $multiline) use ($lang, &$count): void {
            if (!array_key_exists($key, $row)) {
                return;
            }
            $texts = (array) ($record->{$column} ?? []);
            $clean = I18nText::clean([$lang => is_string($row[$key]) ? $row[$key] : ''], $max, $multiline, [$lang]);
            if (isset($clean[$lang])) {
                $texts[$lang] = $clean[$lang];
                $count++;
            } else {
                unset($texts[$lang]);
            }
            $record->{$column} = $texts;
        };

        DB::transaction(function () use ($survey, $file, $sections, $questions, $options, $unknown, $put) {
            foreach (['title' => 'title_i18n', 'description' => 'description_i18n', 'thank_you' => 'thank_you_i18n'] as $key => $column) {
                [$max, $multiline] = Survey::TEXTS[$column];
                $put($survey, $column, $file, $key, $max, $multiline);
            }
            $survey->save();
            foreach ($file['sections'] as $sRow) {
                $section = is_array($sRow) ? $sections->get($sRow['id'] ?? null) : null;
                $section ?? $unknown();
                $put($section, 'title_i18n', $sRow, 'title', ...SurveySection::TEXTS['title_i18n']);
                $put($section, 'description_i18n', $sRow, 'description', ...SurveySection::TEXTS['description_i18n']);
                $section->save();
                foreach (is_array($sRow['questions'] ?? null) ? $sRow['questions'] : [] as $qRow) {
                    $question = is_array($qRow) ? $questions->get($qRow['id'] ?? null) : null;
                    ($question !== null && $question->section_id === $section->id) || $unknown();
                    foreach (['title' => 'title_i18n', 'help' => 'help_i18n', 'scale_min_label' => 'scale_min_label_i18n', 'scale_max_label' => 'scale_max_label_i18n'] as $key => $column) {
                        $put($question, $column, $qRow, $key, ...SurveyQuestion::TEXTS[$column]);
                    }
                    $question->save();
                    foreach (is_array($qRow['options'] ?? null) ? $qRow['options'] : [] as $oRow) {
                        $option = is_array($oRow) ? $options->get($oRow['id'] ?? null) : null;
                        ($option !== null && $option->question_id === $question->id) || $unknown();
                        $put($option, 'label_i18n', $oRow, 'label', ...SurveyOption::TEXTS['label_i18n']);
                        $option->save();
                    }
                }
            }
        });

        return $count;
    }
}
