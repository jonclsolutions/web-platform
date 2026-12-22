<?php
/**
 * @file SurveyResults.php
 * @path app/Apps/Surveys/Support/SurveyResults.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The results of a survey for the administration: the summary of every question (for
 *   the charts - the counts of the choices and of "Other…", the spread and the average of a scale,
 *   the average / lowest / highest number, the first / last date, the number of texts), the rows of
 *   the responses (one readable cell per question) and the CSV export of them.
 * @note The texts of the questions and choices are in the language of the administration (Czech
 *   when missing).
 * @dependencies Survey, SurveyQuestion, SurveyOption, SurveyResponse, SurveyAnswer, SurveysLanguage.
 */

namespace App\Apps\Surveys\Support;

use App\Apps\Surveys\Models\Survey;
use App\Apps\Surveys\Models\SurveyAnswer;
use App\Apps\Surveys\Models\SurveyOption;
use App\Apps\Surveys\Models\SurveyQuestion;
use App\Apps\Surveys\Models\SurveyResponse;
use App\Apps\Surveys\Models\SurveySection;
use Illuminate\Support\Collection;

final class SurveyResults
{
    /** @description Latest own texts of "Other…" / texts listed in the summary of a question. */
    public const LATEST_TEXTS = 20;

    /**
     * @description The questions of a survey in their order (sections, then questions).
     * @param Survey $survey
     * @return Collection<int, SurveyQuestion>
     */
    public static function questions(Survey $survey): Collection
    {
        $survey->loadMissing('sections.questions.options');

        return $survey->sections->flatMap(fn (SurveySection $section) => $section->questions)->values();
    }

    /**
     * @description The summary of every question.
     * @param Survey $survey
     * @param string $lang Language of the texts.
     * @param array<int, int>|null $responseIds Only these responses (a filter); null = all.
     * @return array{responses: int, questions: array<int, array<string, mixed>>}
     */
    public static function summary(Survey $survey, string $lang, ?array $responseIds = null): array
    {
        $questions = self::questions($survey);
        $answers = SurveyAnswer::query()->whereIn('question_id', $questions->pluck('id'))
            ->when($responseIds !== null, fn ($query) => $query->whereIn('response_id', $responseIds))
            ->orderBy('id')
            ->get(['question_id', 'value', 'other_text'])->groupBy('question_id');
        $out = [];
        foreach ($questions as $question) {
            $rows = $answers->get($question->id, collect());
            $values = $rows->pluck('value');
            $item = [
                'id' => $question->id,
                'type' => $question->type,
                'title' => SurveysLanguage::pick((array) $question->title_i18n, $lang),
                'answered' => $rows->count(),
            ];
            if ($question->hasChoices()) {
                $counts = array_fill_keys($question->options->pluck('id')->all(), 0);
                $other = 0;
                foreach ($values as $value) {
                    foreach ((array) $value as $picked) {
                        if ($picked === SurveyFlow::OTHER) {
                            $other++;
                        } elseif (isset($counts[$picked])) {
                            $counts[$picked]++;
                        }
                    }
                }
                $item['options'] = $question->options->map(fn (SurveyOption $option) => [
                    'id' => $option->id,
                    'label' => SurveysLanguage::pick((array) $option->label_i18n, $lang),
                    'count' => $counts[$option->id] ?? 0,
                ])->values()->all();
                $item['other'] = $question->allow_other ? [
                    'count' => $other,
                    'latest' => self::grouped($rows->pluck('other_text')->filter()),
                ] : null;
            } elseif ($question->type === SurveyQuestion::TYPE_SCALE) {
                $min = $question->scale_min ?? 1;
                $max = $question->scale_max ?? 5;
                $spread = array_fill_keys(range($min, $max), 0);
                foreach ($values as $value) {
                    if (isset($spread[(int) $value])) {
                        $spread[(int) $value]++;
                    }
                }
                $item['scale'] = [
                    'min' => $min,
                    'max' => $max,
                    'min_label' => SurveysLanguage::pick((array) $question->scale_min_label_i18n, $lang),
                    'max_label' => SurveysLanguage::pick((array) $question->scale_max_label_i18n, $lang),
                    'counts' => array_map(fn ($count, $value) => ['value' => $value, 'count' => $count], $spread, array_keys($spread)),
                    'average' => $values->isEmpty() ? null : round($values->avg(), 2),
                ];
            } elseif ($question->type === SurveyQuestion::TYPE_NUMBER) {
                $item['number'] = $values->isEmpty() ? null : [
                    'average' => round((float) $values->avg(), 2), 'min' => $values->min(), 'max' => $values->max(),
                ];
            } elseif ($question->type === SurveyQuestion::TYPE_DATE) {
                $item['date'] = $values->isEmpty() ? null : ['first' => $values->min(), 'last' => $values->max()];
            } else {
                $item['latest'] = self::grouped($values);
            }
            $out[] = $item;
        }

        return ['responses' => $responseIds !== null ? count($responseIds) : $survey->responses()->count(), 'questions' => $out];
    }

    /**
     * @description The texts of the answers grouped (the same text once with its count, UX audit
     *   C7): the most frequent first, then the newest; at most LATEST_TEXTS.
     * @param Collection<int, mixed> $texts Texts in the order of the answers (oldest first).
     * @return array<int, array{text: string, count: int}>
     */
    private static function grouped(Collection $texts): array
    {
        $groups = [];
        foreach ($texts->reverse()->values() as $position => $text) {
            $key = mb_strtolower(trim((string) $text));
            if ($key === '') {
                continue;
            }
            $groups[$key] ??= ['text' => trim((string) $text), 'count' => 0, 'newest' => $position];
            $groups[$key]['count']++;
        }
        usort($groups, fn (array $a, array $b) => [$b['count'], $a['newest']] <=> [$a['count'], $b['newest']]);

        return array_map(fn (array $group) => ['text' => $group['text'], 'count' => $group['count']], array_slice($groups, 0, self::LATEST_TEXTS));
    }

    /**
     * @description One readable cell of an answer.
     * @param SurveyQuestion $question
     * @param SurveyAnswer|null $answer
     * @param string $lang Language of the texts of the choices.
     * @param string $otherLabel Word for "Other" in the language.
     * @return string '' = not answered.
     */
    public static function cell(SurveyQuestion $question, ?SurveyAnswer $answer, string $lang, string $otherLabel): string
    {
        if ($answer === null) {
            return '';
        }
        if (!$question->hasChoices()) {
            return is_scalar($answer->value) ? (string) $answer->value : '';
        }
        $labels = $question->options->keyBy('id');
        $parts = [];
        foreach ((array) $answer->value as $picked) {
            if ($picked === SurveyFlow::OTHER) {
                $parts[] = $otherLabel . ': ' . (string) $answer->other_text;
            } elseif ($labels->has($picked)) {
                $parts[] = SurveysLanguage::pick((array) $labels[$picked]->label_i18n, $lang);
            }
        }

        return implode('; ', $parts);
    }

    /**
     * @description The rows of responses: id, time, language, duration and the cell of every question.
     * @param Survey $survey
     * @param iterable<SurveyResponse> $responses Responses with their answers.
     * @param string $lang Language of the texts.
     * @param string $otherLabel Word for "Other".
     * @return array<int, array<string, mixed>>
     */
    public static function rows(Survey $survey, iterable $responses, string $lang, string $otherLabel): array
    {
        $questions = self::questions($survey);
        $rows = [];
        foreach ($responses as $response) {
            $byQuestion = $response->answers->keyBy('question_id');
            $cells = [];
            foreach ($questions as $question) {
                $cells[(string) $question->id] = self::cell($question, $byQuestion->get($question->id), $lang, $otherLabel);
            }
            $rows[] = [
                'id' => $response->id,
                'created_at' => $response->created_at?->toIso8601String(),
                'lang' => $response->lang,
                'duration_seconds' => $response->duration_seconds,
                'answers' => $cells,
            ];
        }

        return $rows;
    }
}
