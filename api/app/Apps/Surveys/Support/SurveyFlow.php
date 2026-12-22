<?php
/**
 * @file SurveyFlow.php
 * @path app/Apps/Surveys/Support/SurveyFlow.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The answers of a public response: walks the sections the respondent went through
 *   (the jumps of the answers, else "after the section"), checks the answer of every question of
 *   those sections by its type and whether it is required, and returns what is stored. Answers of
 *   sections the respondent skipped are dropped (they were not shown).
 * @note A jump goes only forward (SurveyStructure), so the walk always ends.
 * @note Stored values: a text / e-mail (string), a number (int or float), a date (Y-m-d), a scale
 *   (int), choices (array of option ids, plus the string 'other' for "Other…" with its own text).
 * @dependencies Survey, SurveySection, SurveyQuestion, SurveyOption, SurveyStructure.
 */

namespace App\Apps\Surveys\Support;

use App\Apps\Surveys\Models\Survey;
use App\Apps\Surveys\Models\SurveyOption;
use App\Apps\Surveys\Models\SurveyQuestion;
use App\Apps\Surveys\Models\SurveySection;
use DateTime;
use Illuminate\Validation\ValidationException;

final class SurveyFlow
{
    /** @description The token of "Other…" in the answer of a choice question. */
    public const OTHER = 'other';

    /** @description Longest answers (characters). */
    public const MAX_SHORT = 500;
    public const MAX_LONG = 5000;
    public const MAX_OTHER = 500;

    /** @description Largest absolute number of a number question. */
    public const MAX_NUMBER = 1000000000000;

    /**
     * @description The answers to store, checked against the survey.
     * @param Survey $survey A survey with its sections, questions and choices.
     * @param array<string|int, mixed> $answers Question id => answer of the request.
     * @param array<string|int, mixed> $other Question id => own text of "Other…".
     * @return array<int, array{question_id: int, value: mixed, other_text: string|null}>
     * @throws ValidationException `answers.<id>` => code of the problem (required, invalid, too_long,
     *   other_required, out_of_range).
     */
    public static function check(Survey $survey, array $answers, array $other): array
    {
        $survey->loadMissing('sections.questions.options');
        $sections = $survey->sections->values();
        $position = [];
        foreach ($sections as $index => $section) {
            $position[$section->id] = $index;
        }

        $errors = [];
        $stored = [];
        $index = 0;
        while ($index !== null && $index < $sections->count()) {
            /** @var SurveySection $section */
            $section = $sections[$index];
            $jump = null;
            foreach ($section->questions as $question) {
                [$value, $otherText, $error] = self::answer($question, $answers[$question->id] ?? null, $other[$question->id] ?? null);
                if ($error !== null) {
                    $errors["answers.{$question->id}"] = [$error];
                    continue;
                }
                if ($value === null) {
                    continue;
                }
                $stored[] = ['question_id' => $question->id, 'value' => $value, 'other_text' => $otherText];
                if (in_array($question->type, SurveyQuestion::JUMP_TYPES, true)) {
                    $chosen = $question->options->firstWhere('id', $value[0] ?? null);
                    if ($chosen instanceof SurveyOption && ($chosen->go_to_end || $chosen->go_to_section_id !== null)) {
                        $jump = $chosen->go_to_end ? SurveyStructure::END : $chosen->go_to_section_id;
                    }
                }
            }
            $target = $jump ?? ($section->next_is_end ? SurveyStructure::END : $section->next_section_id);
            if ($target === SurveyStructure::END) {
                $index = null;
            } elseif ($target !== null && isset($position[$target]) && $position[$target] > $index) {
                $index = $position[$target];
            } else {
                $index++;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $stored;
    }

    /**
     * @description The answer of one question.
     * @param SurveyQuestion $question
     * @param mixed $raw Answer of the request.
     * @param mixed $rawOther Own text of "Other…".
     * @return array{0: mixed, 1: string|null, 2: string|null} [value to store (null = none), other
     *   text, error code]
     */
    private static function answer(SurveyQuestion $question, mixed $raw, mixed $rawOther): array
    {
        $empty = $raw === null || $raw === '' || $raw === [];
        if ($empty) {
            return [null, null, $question->is_required ? 'required' : null];
        }

        return match ($question->type) {
            SurveyQuestion::TYPE_SHORT => self::text($raw, self::MAX_SHORT, false, $question),
            SurveyQuestion::TYPE_LONG => self::text($raw, self::MAX_LONG, true, $question),
            SurveyQuestion::TYPE_EMAIL => self::email($raw, $question),
            SurveyQuestion::TYPE_NUMBER => self::inRange(self::number($raw), $question),
            SurveyQuestion::TYPE_DATE => self::inRange(self::date($raw), $question),
            SurveyQuestion::TYPE_SCALE => self::scale($raw, $question),
            default => self::choices($raw, $rawOther, $question),
        };
    }

    /** @return array{0: mixed, 1: null, 2: string|null} */
    private static function text(mixed $raw, int $max, bool $multiline, SurveyQuestion $question): array
    {
        if (!is_string($raw)) {
            return [null, null, 'invalid'];
        }
        $text = trim($multiline ? str_replace("\r\n", "\n", $raw) : (string) preg_replace('/\s+/u', ' ', $raw));
        if ($text === '') {
            return [null, null, $question->is_required ? 'required' : null];
        }

        return mb_strlen($text) > $max ? [null, null, 'too_long'] : [$text, null, null];
    }

    /** @return array{0: mixed, 1: null, 2: string|null} */
    private static function email(mixed $raw, SurveyQuestion $question): array
    {
        [$text, , $error] = self::text($raw, 254, false, $question);
        if ($error !== null || $text === null) {
            return [null, null, $error];
        }

        return filter_var($text, FILTER_VALIDATE_EMAIL) ? [$text, null, null] : [null, null, 'invalid'];
    }

    /** @return array{0: mixed, 1: null, 2: string|null} */
    private static function number(mixed $raw): array
    {
        $text = is_int($raw) || is_float($raw) ? (string) $raw : (is_string($raw) ? str_replace([' ', ','], ['', '.'], trim($raw)) : '');
        if (!is_numeric($text) || abs((float) $text) > self::MAX_NUMBER) {
            return [null, null, 'invalid'];
        }
        $number = $text + 0;

        return [is_float($number) ? round($number, 6) : $number, null, null];
    }

    /**
     * @description A number / date out of the range of the question = 'out_of_range'.
     * @param array{0: mixed, 1: null, 2: string|null} $checked The answer of number() / date().
     * @param SurveyQuestion $question
     * @return array{0: mixed, 1: null, 2: string|null}
     */
    private static function inRange(array $checked, SurveyQuestion $question): array
    {
        [$value, , $error] = $checked;
        if ($error !== null || $value === null) {
            return $checked;
        }
        $number = $question->type === SurveyQuestion::TYPE_NUMBER;
        $below = $question->range_min !== null && ($number ? $value < (float) $question->range_min : $value < $question->range_min);
        $above = $question->range_max !== null && ($number ? $value > (float) $question->range_max : $value > $question->range_max);

        return $below || $above ? [null, null, 'out_of_range'] : $checked;
    }

    /** @return array{0: mixed, 1: null, 2: string|null} */
    private static function date(mixed $raw): array
    {
        $date = is_string($raw) ? DateTime::createFromFormat('!Y-m-d', $raw) : false;

        return $date && $date->format('Y-m-d') === $raw ? [$raw, null, null] : [null, null, 'invalid'];
    }

    /** @return array{0: mixed, 1: null, 2: string|null} */
    private static function scale(mixed $raw, SurveyQuestion $question): array
    {
        $value = filter_var($raw, FILTER_VALIDATE_INT);
        $min = $question->scale_min ?? 1;
        $max = $question->scale_max ?? 5;

        return $value !== false && $value >= $min && $value <= $max ? [$value, null, null] : [null, null, 'invalid'];
    }

    /** @return array{0: mixed, 1: string|null, 2: string|null} */
    private static function choices(mixed $raw, mixed $rawOther, SurveyQuestion $question): array
    {
        $multiple = $question->type === SurveyQuestion::TYPE_MULTIPLE;
        $picked = $multiple ? (is_array($raw) ? array_values($raw) : null) : [$raw];
        if ($picked === null || count($picked) > $question->options->count() + 1) {
            return [null, null, 'invalid'];
        }
        $valid = $question->options->pluck('id')->all();
        $value = [];
        foreach ($picked as $item) {
            if ($item === self::OTHER && $question->allow_other) {
                $value[] = self::OTHER;
            } elseif (is_numeric($item) && in_array((int) $item, $valid, true)) {
                $value[] = (int) $item;
            } else {
                return [null, null, 'invalid'];
            }
        }
        $value = array_values(array_unique($value, SORT_REGULAR));
        $otherText = null;
        if (in_array(self::OTHER, $value, true)) {
            $otherText = is_string($rawOther) ? trim((string) preg_replace('/\s+/u', ' ', $rawOther)) : '';
            if ($otherText === '') {
                return [null, null, 'other_required'];
            }
            if (mb_strlen($otherText) > self::MAX_OTHER) {
                return [null, null, 'too_long'];
            }
        }

        return [$value, $otherText, null];
    }
}
