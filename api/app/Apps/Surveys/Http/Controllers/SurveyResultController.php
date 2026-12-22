<?php
/**
 * @file SurveyResultController.php
 * @path app/Apps/Surveys/Http/Controllers/SurveyResultController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Results of a survey (surveys/surveys/{id}/results):
 *   - the summary of every question for the charts;
 *   - the responses as rows of the shared table (one readable cell `a_<question id>` per question;
 *     the filter builder - id, time, language, seconds - and one choice of one question "who
 *     answered X"; sorting; paging); the summary follows the same filters;
 *   - the CSV export of the same rows (UTF-8 with BOM for Excel; cells starting with = + - @ get
 *     an apostrophe - no formula injection);
 *   - delete one response, the selected ones (the table) or all of them (logged with the count; no
 *     answer is logged).
 * @note The responses are anonymous: no IP, no account, no browser is stored.
 * @dependencies Survey, SurveyResponse, SurveyResults, SurveyFlow, SurveyLog, LogsActivity, AppTime.
 */

namespace App\Apps\Surveys\Http\Controllers;

use App\Apps\Surveys\Models\Survey;
use App\Apps\Surveys\Models\SurveyLog;
use App\Apps\Surveys\Models\SurveyQuestion;
use App\Apps\Surveys\Models\SurveyResponse;
use App\Apps\Surveys\Support\SurveyFlow;
use App\Apps\Surveys\Support\SurveyResults;
use App\Apps\Surveys\Support\SurveysLanguage;
use App\Http\Controllers\Controller;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Time\AppTime;
use App\Traits\AppliesSafeSorting;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SurveyResultController extends Controller
{
    use AppliesSafeSorting, LogsActivity;

    /** @description The word for "Other" in the cells, per language of the administration. */
    private const OTHER_LABEL = ['cz' => 'Jiné', 'en' => 'Other'];

    /**
     * @description The summary of every question.
     * @param Request $request lang (texts of the questions; Czech default) + the filters of rows().
     * @param int $id
     * @return JsonResponse { responses, questions: [...] }
     */
    public function summary(Request $request, int $id): JsonResponse
    {
        $survey = $this->survey($id);
        $ids = $this->hasFilters($request) ? $this->filtered($request, $survey)->pluck('id')->all() : null;

        return $this->respond(SurveyResults::summary($survey, $this->lang($request), $ids));
    }

    /**
     * @description The responses as rows of the shared table (newest first by default): id,
     *   created_at, lang, duration_seconds and `a_<question id>` - the readable answer. A page; all
     *   of them (`no_pagination` - the export of the table, at most export_max); or the data of
     *   the graph report (`export=report`: `fields`, `date_from` / `date_to` - the days of the
     *   person; logged as `generate_report` by LogDataExport like every export of the table).
     * @param Request $request lang (texts), page, per_page, sort_by / sort_direction, filters,
     *   no_pagination, export, fields, date_from, date_to.
     * @param int $id
     * @return JsonResponse Rows (paginated with the meta of the list, or all).
     */
    public function responses(Request $request, int $id): JsonResponse
    {
        $survey = $this->survey($id);
        $lang = $this->lang($request);
        $query = $this->filtered($request, $survey)->with('answers');
        $this->applySorting($query, $request, 'id', 'desc');
        $flatten = fn (iterable $responses) => array_map(function (array $row) {
            $flat = array_diff_key($row, ['answers' => true]);
            foreach ($row['answers'] as $question => $cell) {
                $flat["a_{$question}"] = $cell;
            }

            return $flat;
        }, SurveyResults::rows($survey, $responses, $lang, $this->otherLabel($lang)));

        if ($request->input('export') === 'report') {
            $request->validate([
                'date_from' => ['nullable', 'date_format:Y-m-d'],
                'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
                'fields' => ['nullable', 'string', 'max:2000'],
            ]);
            if ($request->filled('date_from')) {
                $query->where('created_at', '>=', AppTime::dayRange((string) $request->input('date_from'))[0]);
            }
            if ($request->filled('date_to')) {
                $query->where('created_at', '<', AppTime::dayRange((string) $request->input('date_to'))[1]);
            }
            $fields = array_filter(array_map('trim', explode(',', (string) $request->input('fields', ''))));
            $rows = $flatten($query->limit((int) config('surveys.export_max'))->get());

            return $this->respond(array_map(fn (array $row) => $fields === [] ? $row
                : array_intersect_key($row, array_flip(['created_at', ...$fields])), $rows));
        }
        if (filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN)) {
            return $this->respond($flatten($query->limit((int) config('surveys.export_max'))->get()));
        }
        $perPage = max(1, min((int) config('surveys.responses_per_page_max'), (int) $request->input('per_page', config('surveys.responses_per_page'))));
        $page = $query->paginate($perPage);
        $page->setCollection(collect($flatten($page->items())));

        return $this->respondPaginated($page);
    }

    /**
     * @description Deletes one response (the row button of the table).
     * @param Request $request
     * @param int $id Survey.
     * @param int $responseId
     * @return JsonResponse { deleted: true }
     */
    public function destroyOne(Request $request, int $id, int $responseId): JsonResponse
    {
        $survey = $this->survey($id);
        $survey->responses()->whereKey($responseId)->firstOrFail()->delete();
        $this->logDeleted($request, $survey, 1);

        return $this->respond(['deleted' => true]);
    }

    /**
     * @description Deletes the selected responses (the selection of the table).
     * @param Request $request ids (1-bulk_max integers)
     * @param int $id Survey.
     * @return JsonResponse { deleted_count, skipped_count, requested }
     */
    public function bulkDestroy(Request $request, int $id): JsonResponse
    {
        $survey = $this->survey($id);
        $validated = $request->validate(['ids' => 'required|array|min:1|max:' . config('surveys.bulk_max'), 'ids.*' => 'integer']);
        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));
        $deleted = $survey->responses()->whereIn('id', $ids)->delete();
        $this->logDeleted($request, $survey, $deleted);

        return $this->respond(['deleted_count' => $deleted, 'skipped_count' => count($ids) - $deleted, 'requested' => count($ids)]);
    }

    /**
     * @description The responses (with the filters) as a CSV file; `split=1` puts every choice
     *   of a checkbox question into its own 1 / 0 column.
     * @param Request $request lang, filters.
     * @param int $id
     * @return StreamedResponse
     */
    public function export(Request $request, int $id): StreamedResponse
    {
        $survey = $this->survey($id);
        $lang = $this->lang($request);
        $zone = AppTime::zone($request);
        $query = $this->filtered($request, $survey)->orderBy('id')->limit((int) config('surveys.export_max'));
        $other = $this->otherLabel($lang);
        $this->logAction($request, SurveyLog::class, 'responses_exported', 'Survey',
            "Responses of the survey \"{$survey->title}\" (ID: {$survey->id}) were exported to CSV.", $survey->id, 'Survey');

        // `split`: a checkbox question as one 1 / 0 column per choice (+ the own text of "Other…")
        // - the counts per choice in a spreadsheet (UX audit C9)
        $split = $request->boolean('split');
        $questions = SurveyResults::questions($survey);
        $header = ['ID', 'Time', 'Language', 'Seconds'];
        foreach ($questions as $question) {
            $title = SurveysLanguage::pick((array) $question->title_i18n, $lang);
            if ($split && $question->type === SurveyQuestion::TYPE_MULTIPLE) {
                foreach ($question->options as $option) {
                    $header[] = $title . ': ' . SurveysLanguage::pick((array) $option->label_i18n, $lang);
                }
                if ($question->allow_other) {
                    $header[] = $title . ': ' . $other;
                }
            } else {
                $header[] = $title;
            }
        }

        return response()->streamDownload(function () use ($survey, $query, $questions, $header, $split, $lang, $zone, $other) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_map([self::class, 'safe'], $header));
            $query->with('answers')->chunk(500, function ($responses) use ($out, $survey, $questions, $split, $lang, $zone, $other) {
                foreach ($responses as $response) {
                    $byQuestion = $response->answers->keyBy('question_id');
                    $cells = [$response->id, AppTime::display($response->created_at, 'Y-m-d H:i', $zone), $response->lang, $response->duration_seconds ?? ''];
                    foreach ($questions as $question) {
                        $answer = $byQuestion->get($question->id);
                        if ($split && $question->type === SurveyQuestion::TYPE_MULTIPLE) {
                            $picked = $answer ? (array) $answer->value : [];
                            foreach ($question->options as $option) {
                                $cells[] = $answer ? (in_array($option->id, $picked, true) ? 1 : 0) : '';
                            }
                            if ($question->allow_other) {
                                $cells[] = $answer && in_array(SurveyFlow::OTHER, $picked, true) ? (string) $answer->other_text : '';
                            }
                        } else {
                            $cells[] = SurveyResults::cell($question, $answer, $lang, $other);
                        }
                    }
                    fputcsv($out, array_map([self::class, 'safe'], $cells));
                }
            });
            fclose($out);
        }, 'survey-' . $survey->id . '-responses.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @description Deletes chosen responses (`ids`) or all of them (`all: true`).
     * @param Request $request ids (1-bulk_max integers) | all
     * @param int $id
     * @return JsonResponse { deleted_count }
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $survey = $this->survey($id);
        $validated = $request->validate([
            'all' => 'sometimes|boolean',
            'ids' => 'required_without:all|array|min:1|max:' . config('surveys.bulk_max'),
            'ids.*' => 'integer',
        ]);
        $query = $survey->responses();
        if (!($validated['all'] ?? false)) {
            $query->whereIn('id', array_map('intval', $validated['ids'] ?? []));
        }
        $deleted = $query->delete();
        $this->logDeleted($request, $survey, $deleted);

        return $this->respond(['deleted_count' => $deleted]);
    }

    /**
     * @description Logs deleted responses (the count only).
     * @param Request $request
     * @param Survey $survey
     * @param int $count
     * @return void
     */
    private function logDeleted(Request $request, Survey $survey, int $count): void
    {
        if ($count > 0) {
            $this->logAction($request, SurveyLog::class, 'responses_deleted', 'Survey',
                "{$count} responses of the survey \"{$survey->title}\" (ID: {$survey->id}) were deleted.", $survey->id, 'Survey');
        }
    }

    /**
     * @description A survey with its structure.
     * @param int $id
     * @return Survey
     */
    private function survey(int $id): Survey
    {
        return Survey::with('sections.questions.options')->findOrFail($id);
    }

    /**
     * @description Fields of the filter builder of the responses.
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id' => ListField::number('id'),
            'created_at' => ListField::date('created_at'),
            'lang' => ListField::text('lang'),
            'duration_seconds' => ListField::number('duration_seconds'),
        ];
    }

    /**
     * @description The responses of the filters: the conditions of the filter builder (id, time,
     *   language of the respondent, seconds) and `question` + `option` (the responses that picked
     *   that choice; `option=other` = "Other…").
     * @param Request $request
     * @param Survey $survey
     * @return Builder<SurveyResponse>
     */
    private function filtered(Request $request, Survey $survey): Builder
    {
        $request->validate([
            'question' => 'sometimes|nullable|integer',
            'option' => 'sometimes|nullable|string|max:20',
            'search' => 'sometimes|nullable|string|max:200',
        ]);
        $query = SurveyResponse::query()->where('survey_id', $survey->id);
        ListFilter::apply($query, $request, $this->filterFields());
        // the search of the filter builder: a text in any answer or own text of "Other…" - the way to
        // every response of one person (an e-mail) for a GDPR request of access / erasure
        // (security audit 2026-12-22 S5; it was ignored before)
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->whereHas('answers', function (Builder $answers) use ($search) {
                $answers->where(function (Builder $either) use ($search) {
                    Like::contains($either, 'value', $search, 'or');
                    // the json column keeps a text with diacritics escaped ("p\u0159\u00edli\u0161")
                    $escaped = substr((string) json_encode($search), 1, -1);
                    if ($escaped !== $search) {
                        Like::contains($either, 'value', $escaped, 'or');
                    }
                    Like::contains($either, 'other_text', $search, 'or');
                });
            });
        }
        if ($request->filled('question') && $request->filled('option')) {
            $question = SurveyResults::questions($survey)->firstWhere('id', (int) $request->input('question'));
            if ($question === null || !$question->hasChoices()) {
                throw ValidationException::withMessages(['question' => ['The survey has no such choice question.']]);
            }
            $option = (string) $request->input('option');
            $value = $option === SurveyFlow::OTHER ? SurveyFlow::OTHER : (int) $option;
            // the answers are few per question: matched in PHP (json columns differ per database)
            $ids = $question->answers()->get(['response_id', 'value'])
                ->filter(fn ($answer) => in_array($value, (array) $answer->value, true))
                ->pluck('response_id')->all();
            $query->whereIn('id', $ids);
        }

        return $query;
    }

    /**
     * @description Whether the request has a filter of the responses.
     * @param Request $request
     * @return bool
     */
    private function hasFilters(Request $request): bool
    {
        return $request->filled(ListFilter::PARAM) || ($request->filled('question') && $request->filled('option')) || trim((string) $request->input('search', '')) !== '';
    }

    /**
     * @description The language of the texts (any language of the surveys; Czech default).
     * @param Request $request
     * @return string
     */
    private function lang(Request $request): string
    {
        return SurveysLanguage::known($request->input('lang')) ?? SurveysLanguage::PRIMARY;
    }

    /**
     * @description The word for "Other".
     * @param string $lang
     * @return string
     */
    private function otherLabel(string $lang): string
    {
        return self::OTHER_LABEL[$lang] ?? self::OTHER_LABEL['en'];
    }

    /**
     * @description A CSV cell that no spreadsheet runs as a formula.
     * @param mixed $value
     * @return string
     */
    public static function safe(mixed $value): string
    {
        $text = (string) $value;

        if (is_int($value) || is_float($value) || is_numeric($text)) {
            return $text;
        }

        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $text : $text;
    }
}
