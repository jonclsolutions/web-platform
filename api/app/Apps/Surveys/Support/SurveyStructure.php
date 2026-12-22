<?php
/**
 * @file SurveyStructure.php
 * @path app/Apps/Surveys/Support/SurveyStructure.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The sections, questions and choices of a survey: the shape of the administration
 *   (all languages, ids and the keys of the jumps), saving that shape (an upsert by id - kept ids,
 *   new rows created, missing ones deleted; jumps remapped from the keys of the request), the shape
 *   of the public page in one language and the checks before publishing.
 * @note Jumps go only forward (to a LATER section) or to the end - so a respondent can never loop.
 *   A section is referenced by its `key`: the id of a saved one (as text) or any new key of the
 *   request ("new-1").
 * @dependencies Survey, SurveySection, SurveyQuestion, SurveyOption, SurveysLanguage, I18nText.
 */

namespace App\Apps\Surveys\Support;

use App\Apps\Surveys\Models\Survey;
use App\Apps\Surveys\Models\SurveyOption;
use App\Apps\Surveys\Models\SurveyQuestion;
use App\Apps\Surveys\Models\SurveySection;
use App\Support\I18n\I18nText;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SurveyStructure
{
    /** @description The end of the survey as the target of a jump. */
    public const END = 'end';

    /** @description Range of a scale: the lowest start and the highest end. */
    public const SCALE_MIN = [0, 1];
    public const SCALE_MAX_TOP = 10;

    /**
     * @description The structure for the administration (every language, ids, keys of the jumps).
     * @param Survey $survey
     * @return array<int, array<string, mixed>> The sections.
     */
    public static function forAdmin(Survey $survey): array
    {
        $survey->loadMissing('sections.questions.options');

        return $survey->sections->map(fn (SurveySection $section) => [
            'id' => $section->id,
            'key' => (string) $section->id,
            'title_i18n' => (object) ($section->title_i18n ?? []),
            'description_i18n' => (object) ($section->description_i18n ?? []),
            'next' => $section->next_is_end ? self::END : ($section->next_section_id !== null ? (string) $section->next_section_id : null),
            'questions' => $section->questions->map(fn (SurveyQuestion $question) => [
                'id' => $question->id,
                'type' => $question->type,
                'is_required' => (bool) $question->is_required,
                'allow_other' => (bool) $question->allow_other,
                'title_i18n' => (object) ($question->title_i18n ?? []),
                'help_i18n' => (object) ($question->help_i18n ?? []),
                'scale_min' => $question->scale_min,
                'scale_max' => $question->scale_max,
                'range_min' => $question->range_min,
                'range_max' => $question->range_max,
                'scale_min_label_i18n' => (object) ($question->scale_min_label_i18n ?? []),
                'scale_max_label_i18n' => (object) ($question->scale_max_label_i18n ?? []),
                'options' => $question->options->map(fn (SurveyOption $option) => [
                    'id' => $option->id,
                    'label_i18n' => (object) ($option->label_i18n ?? []),
                    'go_to' => $option->go_to_end ? self::END : ($option->go_to_section_id !== null ? (string) $option->go_to_section_id : null),
                ])->values()->all(),
            ])->values()->all(),
        ])->values()->all();
    }

    /**
     * @description The structure of the public page in one language (Czech where a text misses).
     * @param Survey $survey
     * @param string $lang Language code.
     * @return array<int, array<string, mixed>> The sections.
     */
    public static function forPublic(Survey $survey, string $lang): array
    {
        $survey->loadMissing('sections.questions.options');
        $text = fn ($texts) => SurveysLanguage::pick((array) ($texts ?? []), $lang);

        return $survey->sections->map(fn (SurveySection $section) => [
            'id' => $section->id,
            'title' => $text($section->title_i18n),
            'description' => $text($section->description_i18n),
            'next' => $section->next_is_end ? self::END : $section->next_section_id,
            'questions' => $section->questions->map(fn (SurveyQuestion $question) => [
                'id' => $question->id,
                'type' => $question->type,
                'required' => (bool) $question->is_required,
                'allow_other' => $question->hasChoices() && $question->allow_other,
                'title' => $text($question->title_i18n),
                'help' => $text($question->help_i18n),
                'scale' => $question->type === SurveyQuestion::TYPE_SCALE ? [
                    'min' => $question->scale_min ?? 1,
                    'max' => $question->scale_max ?? 5,
                    'min_label' => $text($question->scale_min_label_i18n),
                    'max_label' => $text($question->scale_max_label_i18n),
                ] : null,
                'range' => in_array($question->type, [SurveyQuestion::TYPE_NUMBER, SurveyQuestion::TYPE_DATE], true)
                    && ($question->range_min !== null || $question->range_max !== null)
                    ? ['min' => $question->range_min, 'max' => $question->range_max] : null,
                'options' => $question->hasChoices() ? $question->options->map(fn (SurveyOption $option) => [
                    'id' => $option->id,
                    'label' => $text($option->label_i18n),
                    'go_to' => in_array($question->type, SurveyQuestion::JUMP_TYPES, true)
                        ? ($option->go_to_end ? self::END : $option->go_to_section_id) : null,
                ])->values()->all() : [],
            ])->values()->all(),
        ])->values()->all();
    }

    /**
     * @description Validation rules of the structure of a save request (texts cleaned by save()).
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        $max = config('surveys');

        return [
            'sections' => ['present', 'array', 'max:' . $max['max_sections']],
            'sections.*.key' => ['required', 'string', 'max:40', 'distinct'],
            'sections.*.id' => ['nullable', 'integer'],
            'sections.*.title_i18n' => ['sometimes', 'array'],
            'sections.*.description_i18n' => ['sometimes', 'array'],
            'sections.*.next' => ['nullable', 'string', 'max:40'],
            'sections.*.questions' => ['present', 'array', 'max:' . $max['max_questions']],
            'sections.*.questions.*.id' => ['nullable', 'integer'],
            'sections.*.questions.*.type' => ['required', 'string', 'in:' . implode(',', SurveyQuestion::TYPES)],
            'sections.*.questions.*.is_required' => ['sometimes', 'boolean'],
            'sections.*.questions.*.allow_other' => ['sometimes', 'boolean'],
            'sections.*.questions.*.title_i18n' => ['sometimes', 'array'],
            'sections.*.questions.*.help_i18n' => ['sometimes', 'array'],
            'sections.*.questions.*.scale_min' => ['nullable', 'integer', 'in:' . implode(',', self::SCALE_MIN)],
            'sections.*.questions.*.scale_max' => ['nullable', 'integer', 'min:2', 'max:' . self::SCALE_MAX_TOP],
            'sections.*.questions.*.range_min' => ['nullable', 'string', 'max:20'],
            'sections.*.questions.*.range_max' => ['nullable', 'string', 'max:20'],
            'sections.*.questions.*.scale_min_label_i18n' => ['sometimes', 'array'],
            'sections.*.questions.*.scale_max_label_i18n' => ['sometimes', 'array'],
            'sections.*.questions.*.options' => ['present', 'array', 'max:' . $max['max_options']],
            'sections.*.questions.*.options.*.id' => ['nullable', 'integer'],
            'sections.*.questions.*.options.*.label_i18n' => ['sometimes', 'array'],
            'sections.*.questions.*.options.*.go_to' => ['nullable', 'string', 'max:40'],
        ];
    }

    /**
     * @description Saves the structure of a draft: keeps the rows of the sent ids (they must belong
     *   to the survey), creates the new ones, deletes the missing ones; the jumps of the keys become
     *   the ids. Throws a validation error for a jump that does not go forward, too many questions or
     *   an id of another survey.
     * @param Survey $survey A draft.
     * @param array<int, array<string, mixed>> $sections Validated sections of the request.
     * @return void
     */
    public static function save(Survey $survey, array $sections): void
    {
        $sections = array_values($sections);
        $languages = SurveysLanguage::codes();
        $total = array_sum(array_map(fn (array $section) => count($section['questions'] ?? []), $sections));
        if ($total > config('surveys.max_questions')) {
            throw ValidationException::withMessages(['sections' => ['A survey can have at most ' . config('surveys.max_questions') . ' questions.']]);
        }
        self::checkIds($survey, $sections);
        $order = [];
        foreach ($sections as $index => $section) {
            $order[(string) $section['key']] = $index;
        }
        self::checkJumps($sections, $order);

        DB::transaction(function () use ($survey, $sections, $languages) {
            $keep = ['sections' => [], 'questions' => [], 'options' => []];
            $idOfKey = [];
            $saved = [];
            foreach ($sections as $index => $data) {
                $section = SurveySection::query()->where('survey_id', $survey->id)->find($data['id'] ?? 0) ?? new SurveySection(['survey_id' => $survey->id]);
                $section->fill(['sort_order' => $index] + self::texts($data, SurveySection::TEXTS, $languages));
                $section->next_section_id = null;
                $section->next_is_end = false;
                $section->save();
                $keep['sections'][] = $section->id;
                $idOfKey[(string) $data['key']] = $section->id;
                $saved[] = [$section, $data];
            }
            $jumps = [];
            foreach ($saved as [$section, $data]) {
                $next = $data['next'] ?? null;
                $section->next_is_end = $next === self::END;
                $section->next_section_id = $next !== null && $next !== self::END ? $idOfKey[$next] : null;
                $section->save();
                foreach (array_values($data['questions'] ?? []) as $qIndex => $qData) {
                    $question = SurveyQuestion::query()->where('survey_id', $survey->id)->find($qData['id'] ?? 0) ?? new SurveyQuestion(['survey_id' => $survey->id]);
                    $type = $qData['type'];
                    $isScale = $type === SurveyQuestion::TYPE_SCALE;
                    $question->fill([
                        'section_id' => $section->id,
                        'sort_order' => $qIndex,
                        'type' => $type,
                        'is_required' => (bool) ($qData['is_required'] ?? false),
                        'allow_other' => in_array($type, SurveyQuestion::CHOICE_TYPES, true) && (bool) ($qData['allow_other'] ?? false),
                        'scale_min' => $isScale ? (int) ($qData['scale_min'] ?? 1) : null,
                        'scale_max' => $isScale ? (int) ($qData['scale_max'] ?? 5) : null,
                        'range_min' => self::rangeValue($type, $qData['range_min'] ?? null),
                        'range_max' => self::rangeValue($type, $qData['range_max'] ?? null),
                    ] + self::texts($qData, SurveyQuestion::TEXTS, $languages))->save();
                    $keep['questions'][] = $question->id;
                    $choices = in_array($type, SurveyQuestion::CHOICE_TYPES, true);
                    foreach ($choices ? array_values($qData['options'] ?? []) : [] as $oIndex => $oData) {
                        $option = SurveyOption::query()->where('question_id', $question->id)->find($oData['id'] ?? 0) ?? new SurveyOption(['question_id' => $question->id]);
                        $option->fill(['sort_order' => $oIndex] + self::texts($oData, SurveyOption::TEXTS, $languages));
                        $goTo = in_array($type, SurveyQuestion::JUMP_TYPES, true) ? ($oData['go_to'] ?? null) : null;
                        $option->go_to_end = $goTo === self::END;
                        $option->go_to_section_id = $goTo !== null && $goTo !== self::END ? $idOfKey[$goTo] : null;
                        $option->save();
                        $keep['options'][] = $option->id;
                    }
                }
            }
            $questionIds = SurveyQuestion::query()->where('survey_id', $survey->id)->pluck('id');
            SurveyOption::query()->whereIn('question_id', $questionIds)->whereNotIn('id', $keep['options'])->delete();
            SurveyQuestion::query()->where('survey_id', $survey->id)->whereNotIn('id', $keep['questions'])->delete();
            SurveySection::query()->where('survey_id', $survey->id)->whereNotIn('id', $keep['sections'])->delete();
        });
        $survey->unsetRelation('sections');
    }

    /**
     * @description What is missing before a survey can be published: the Czech title, at least one
     *   question, the Czech title of every question, at least one choice with a Czech label for a
     *   choice question, a scale whose start is lower than its end.
     * @param Survey $survey
     * @return array<int, string> Problems (codes with the position: 'question_title:2.3'); [] = ready.
     */
    public static function problems(Survey $survey): array
    {
        $survey->loadMissing('sections.questions.options');
        $cz = SurveysLanguage::PRIMARY;
        $filled = fn ($texts) => is_string(($texts ?? [])[$cz] ?? null) && trim(($texts ?? [])[$cz]) !== '';
        $problems = [];
        if (!$filled($survey->title_i18n)) {
            $problems[] = 'title';
        }
        if ($survey->sections->sum(fn (SurveySection $section) => $section->questions->count()) === 0) {
            $problems[] = 'no_questions';
        }
        foreach ($survey->sections->values() as $s => $section) {
            foreach ($section->questions->values() as $q => $question) {
                $at = ($s + 1) . '.' . ($q + 1);
                if (!$filled($question->title_i18n)) {
                    $problems[] = "question_title:{$at}";
                }
                if ($question->hasChoices()) {
                    if ($question->options->isEmpty()) {
                        $problems[] = "no_options:{$at}";
                    } elseif ($question->options->contains(fn (SurveyOption $option) => !$filled($option->label_i18n))) {
                        $problems[] = "option_label:{$at}";
                    }
                }
                if ($question->range_min !== null && $question->range_max !== null
                    && ($question->type === SurveyQuestion::TYPE_NUMBER ? (float) $question->range_min > (float) $question->range_max : $question->range_min > $question->range_max)) {
                    $problems[] = "range:{$at}";
                }
                if ($question->type === SurveyQuestion::TYPE_SCALE && (int) $question->scale_min >= (int) $question->scale_max) {
                    $problems[] = "scale:{$at}";
                }
            }
        }

        return $problems;
    }

    /**
     * @description Copies the sections, questions and choices of a survey to another one (the jumps
     *   point to the copies).
     * @param Survey $from
     * @param Survey $to A new survey without sections.
     * @return void
     */
    public static function copy(Survey $from, Survey $to): void
    {
        $sections = array_map(function (array $section) {
            $section['id'] = null;
            $section['key'] = 'c' . $section['key'];
            $section['next'] = $section['next'] !== null && $section['next'] !== self::END ? 'c' . $section['next'] : $section['next'];
            $section['questions'] = array_map(function (array $question) {
                $question['id'] = null;
                $question['options'] = array_map(function (array $option) {
                    $option['id'] = null;
                    $option['go_to'] = $option['go_to'] !== null && $option['go_to'] !== self::END ? 'c' . $option['go_to'] : $option['go_to'];

                    return $option;
                }, $question['options']);

                return $question;
            }, $section['questions']);

            return $section;
        }, json_decode(json_encode(self::forAdmin($from)), true));
        self::save($to, $sections);
    }

    /**
     * @description A bound of the range of a number / date question in its stored form: a number
     *   (a comma as the decimal point) or a day Y-m-d; anything else, and every other type, = none.
     * @param string $type Type of the question.
     * @param mixed $value Value of the request.
     * @return string|null
     */
    public static function rangeValue(string $type, mixed $value): ?string
    {
        $text = is_scalar($value) ? trim(str_replace([' ', ','], ['', '.'], (string) $value)) : '';
        if ($text === '') {
            return null;
        }
        if ($type === SurveyQuestion::TYPE_NUMBER) {
            return is_numeric($text) && abs((float) $text) <= SurveyFlow::MAX_NUMBER ? (string) ($text + 0) : null;
        }
        if ($type === SurveyQuestion::TYPE_DATE) {
            $date = \DateTime::createFromFormat('!Y-m-d', $text);

            return $date && $date->format('Y-m-d') === $text ? $text : null;
        }

        return null;
    }

    /**
     * @description The texts of a row of the request, cleaned (only the languages of the surveys).
     * @param array<string, mixed> $data Row of the request.
     * @param array<string, array{0: int, 1: bool}> $columns Column => [max length, multi-line].
     * @param array<int, string> $languages
     * @return array<string, array<string, string>>
     */
    public static function texts(array $data, array $columns, array $languages): array
    {
        $out = [];
        foreach ($columns as $column => [$max, $multiline]) {
            $out[$column] = I18nText::clean($data[$column] ?? [], $max, $multiline, $languages);
        }

        return $out;
    }

    /**
     * @description Every sent id belongs to the survey (sections and questions) / to its question
     *   (choices) - otherwise the client works with another survey or stale data.
     * @param Survey $survey
     * @param array<int, array<string, mixed>> $sections
     * @return void
     */
    private static function checkIds(Survey $survey, array $sections): void
    {
        $sectionIds = array_filter(array_column($sections, 'id'));
        $questions = array_merge(...array_map(fn (array $section) => array_values($section['questions'] ?? []), $sections ?: [[]]));
        $questionIds = array_filter(array_column($questions, 'id'));
        $known = SurveySection::query()->where('survey_id', $survey->id)->whereIn('id', $sectionIds)->count() === count(array_unique($sectionIds))
            && SurveyQuestion::query()->where('survey_id', $survey->id)->whereIn('id', $questionIds)->count() === count(array_unique($questionIds))
            && count($sectionIds) === count(array_unique($sectionIds)) && count($questionIds) === count(array_unique($questionIds));
        if ($known) {
            foreach ($questions as $question) {
                $optionIds = array_filter(array_column($question['options'] ?? [], 'id'));
                if ($optionIds === []) {
                    continue;
                }
                $owner = isset($question['id']) ? (int) $question['id'] : 0;
                if (SurveyOption::query()->where('question_id', $owner)->whereIn('id', $optionIds)->count() !== count(array_unique($optionIds))) {
                    $known = false;
                    break;
                }
            }
        }
        if (!$known) {
            throw ValidationException::withMessages(['sections' => ['The survey was changed in the meantime. Reload the page.']]);
        }
    }

    /**
     * @description The jumps of the sections and of the choices go to a later section or the end.
     * @param array<int, array<string, mixed>> $sections
     * @param array<string, int> $order Key => position.
     * @return void
     */
    private static function checkJumps(array $sections, array $order): void
    {
        $forward = fn (?string $target, int $from) => $target === null || $target === self::END
            || (isset($order[$target]) && $order[$target] > $from);
        foreach ($sections as $index => $section) {
            if (!$forward($section['next'] ?? null, $index)) {
                throw ValidationException::withMessages(["sections.{$index}.next" => ['A section can continue only to a later section or to the end.']]);
            }
            foreach (array_values($section['questions'] ?? []) as $q => $question) {
                foreach (array_values($question['options'] ?? []) as $o => $option) {
                    if (!$forward($option['go_to'] ?? null, $index)) {
                        throw ValidationException::withMessages(["sections.{$index}.questions.{$q}.options.{$o}.go_to" => ['An answer can jump only to a later section or to the end.']]);
                    }
                }
            }
        }
    }
}
