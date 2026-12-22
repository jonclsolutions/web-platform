<?php
/**
 * @file SurveyController.php
 * @path app/Apps/Surveys/Http/Controllers/SurveyController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Surveys of the administration (surveys/surveys):
 *   - the list (search, effective state, visibility, filter builder, sorting, the numbers of the
 *     responses and questions);
 *   - the detail with its sections, questions and choices;
 *   - create (the Czech title is enough - a free slug is made of it) and save; a DRAFT saves
 *     everything (texts, slug, visibility, closing date and the whole structure), a published or
 *     closed survey only its closing date and visibility - its questions never change, so no answer
 *     loses its meaning;
 *   - publish (refused while something is missing - the list of the problems), close, reopen;
 *   - duplicate (a new draft with the same questions, no responses), a new secret link, delete
 *     (with its responses), several at once;
 *   - the preview in a language (exactly the public shape, any state);
 *   - the texts of one language as a JSON file (export, import into a draft).
 * @note Every change is one log row of the surveys (no answer is ever logged).
 * @dependencies Survey, SurveyStructure, SurveyTexts, SurveyResource, SurveysLanguage, ListFilter,
 *   LogsActivity, SurveyLog.
 */

namespace App\Apps\Surveys\Http\Controllers;

use App\Apps\Surveys\Http\Resources\SurveyResource;
use App\Apps\Surveys\Models\Survey;
use App\Apps\Surveys\Models\SurveyLog;
use App\Apps\Surveys\Support\SurveysLanguage;
use App\Apps\Surveys\Support\SurveyStructure;
use App\Apps\Surveys\Support\SurveyTexts;
use App\Http\Controllers\Controller;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\I18n\I18nText;
use App\Support\Time\AppTime;
use App\Traits\AppliesSafeSorting;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SurveyController extends Controller
{
    use AppliesSafeSorting, LogsActivity;

    /** @description Default and largest page of the list. */
    private const PER_PAGE = 15;
    private const MAX_PER_PAGE = 100;

    /** @description Shape of a slug (lower-case words joined by dashes). */
    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /** @description Addresses of the public pages a survey can never take (/survey/<slug> would never open). */
    public const RESERVED_SLUGS = ['link', 'embed', 'preview', 'maintenance', 'privacy-policy'];

    /** @description Largest file of the texts (bytes). */
    private const MAX_TEXTS_FILE = 2 * 1024 * 1024;

    /**
     * @description Fields of the filter builder of the list.
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id' => ListField::number('id'),
            'title' => ListField::text('title'),
            'slug' => ListField::text('slug'),
            // the effective state (a published survey past its closing date is closed)
            'status' => ListField::choice(null, Survey::STATUSES, function (Builder $query, string $op, array $values): void {
                $query->where(function (Builder $any) use ($op, $values) {
                    foreach ($values as $value) {
                        $any->orWhere(fn (Builder $one) => $this->whereEffectiveStatus($one, (string) $value));
                    }
                }, null, null, $op === 'eq' ? 'and' : 'and not');
            }),
            'visibility' => ListField::choice('visibility', [Survey::VISIBILITY_PUBLIC, Survey::VISIBILITY_LINK]),
            'closes_at' => ListField::date('closes_at'),
            'published_at' => ListField::date('published_at'),
            'created_at' => ListField::date('created_at'),
        ];
    }

    /**
     * @description The surveys with the numbers of their responses and questions.
     * @param Request $request search, status (effective: draft | published | closed), visibility,
     *   filter conditions, sort_by / sort_direction, page / per_page.
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = Survey::query()->withCount(['responses', 'questions']);
        if ($request->filled('search')) {
            $text = (string) $request->input('search');
            $query->where(function (Builder $group) use ($text) {
                Like::contains($group, 'title', $text, 'or');
                // the titles of the other languages too - the list shows them in the language of the admin
                Like::contains($group, 'title_i18n', $text, 'or');
                Like::contains($group, 'slug', $text, 'or');
            });
        }
        $this->whereEffectiveStatus($query, (string) $request->input('status', ''));
        if (in_array($request->input('visibility'), [Survey::VISIBILITY_PUBLIC, Survey::VISIBILITY_LINK], true)) {
            $query->where('visibility', $request->input('visibility'));
        }
        ListFilter::apply($query, $request, $this->filterFields());
        $this->applySorting($query, $request, 'created_at', 'desc');
        $perPage = max(1, min(self::MAX_PER_PAGE, (int) $request->input('per_page', self::PER_PAGE)));

        return $this->respondPaginated($query->paginate($perPage), SurveyResource::class);
    }

    /**
     * @description One survey with its structure.
     * @param int $id
     * @return JsonResponse
     */
    public function show(int $id): JsonResponse
    {
        return $this->respond(new SurveyResource($this->load($id)));
    }

    /**
     * @description Creates a draft (title, optionally the other texts; a free slug of the title).
     * @param Request $request title_i18n (Czech required), description_i18n?, thank_you_i18n?
     * @return JsonResponse 201 with the survey; 422 over the limit of surveys.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'title_i18n' => 'required|array|max:' . I18nText::MAX_LANGUAGES,
            'title_i18n.' . SurveysLanguage::PRIMARY => 'required|string|max:200',
            'description_i18n' => 'sometimes|array|max:' . I18nText::MAX_LANGUAGES,
            'thank_you_i18n' => 'sometimes|array|max:' . I18nText::MAX_LANGUAGES,
        ]);
        if (Survey::count() >= (int) config('surveys.max_surveys')) {
            throw ValidationException::withMessages(['title_i18n' => ['The most surveys were reached.']]);
        }
        $texts = SurveyStructure::texts($request->all(), Survey::TEXTS, SurveysLanguage::codes());
        $survey = Survey::create($texts + [
            'slug' => $this->freeSlug($texts['title_i18n'][SurveysLanguage::PRIMARY] ?? ''),
            'status' => Survey::STATUS_DRAFT,
            'visibility' => Survey::VISIBILITY_LINK,
        ]);
        $this->log($request, 'survey_created', "Survey \"{$survey->title}\" (ID: {$survey->id}) was created.", $survey);

        return $this->respond(new SurveyResource($this->load($survey->id)), 201);
    }

    /**
     * @description Saves a survey. A draft: texts, slug, visibility, closing date and `sections` (the
     *   whole structure). Published or closed: only the closing date and the visibility (anything
     *   else answers 409 SURVEY_LOCKED).
     * @param Request $request
     * @param int $id
     * @return JsonResponse The saved survey.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $survey = Survey::findOrFail($id);
        $request->validate([
            'visibility' => 'sometimes|in:' . Survey::VISIBILITY_PUBLIC . ',' . Survey::VISIBILITY_LINK,
            'closes_at' => 'sometimes|nullable|date',
        ]);
        $locked = array_intersect(array_keys($request->all()), ['title_i18n', 'description_i18n', 'thank_you_i18n', 'slug', 'sections']);
        if (!$survey->isEditable() && $locked !== []) {
            return response()->json(['message' => 'A published survey cannot be changed - duplicate it.', 'error_code' => 'SURVEY_LOCKED'], 409);
        }
        $data = $request->only(['visibility']);
        if ($request->has('closes_at')) {
            $data['closes_at'] = AppTime::parse($request->input('closes_at'), AppTime::zone($request));
            if ($survey->status === Survey::STATUS_PUBLISHED && $data['closes_at'] !== null && !$data['closes_at']->isFuture()) {
                throw ValidationException::withMessages(['closes_at' => ['The closing date must be in the future - or close the survey.']]);
            }
        }
        if ($survey->isEditable()) {
            $rules = SurveyStructure::rules() + [
                'slug' => ['sometimes', 'string', 'max:120', 'regex:' . self::SLUG_PATTERN],
                'title_i18n' => 'sometimes|array',
                'title_i18n.' . SurveysLanguage::PRIMARY => 'sometimes|required|string|max:200',
                'description_i18n' => 'sometimes|array',
                'thank_you_i18n' => 'sometimes|array',
            ];
            if (!$request->has('sections')) {
                $rules = array_filter($rules, fn ($key) => !str_starts_with($key, 'sections'), ARRAY_FILTER_USE_KEY);
            }
            $request->validate($rules);
            if ($request->has('slug') && in_array($request->input('slug'), self::RESERVED_SLUGS, true)) {
                throw ValidationException::withMessages(['slug' => ['This address is used by the public pages.']]);
            }
            if ($request->has('slug') && Survey::where('slug', $request->input('slug'))->whereKeyNot($survey->id)->exists()) {
                throw ValidationException::withMessages(['slug' => ['This address is used by another survey.']]);
            }
            $data += $request->only(['slug']);
            $texts = SurveyStructure::texts($request->all(), Survey::TEXTS, SurveysLanguage::codes());
            foreach (array_keys(Survey::TEXTS) as $column) {
                if ($request->has($column)) {
                    $data[$column] = $texts[$column];
                }
            }
        }

        DB::transaction(function () use ($survey, $data, $request) {
            $survey->fill($data)->save();
            if ($survey->isEditable() && $request->has('sections')) {
                SurveyStructure::save($survey, (array) $request->input('sections'));
                $survey->touch();
            }
        });
        $this->log($request, 'survey_updated', "Survey \"{$survey->title}\" (ID: {$survey->id}) was saved.", $survey);

        return $this->respond(new SurveyResource($this->load($survey->id)));
    }

    /**
     * @description Publishes a draft: from now on it takes answers and its questions never change.
     * @param Request $request
     * @param int $id
     * @return JsonResponse The survey; 422 SURVEY_INCOMPLETE with `problems`; 409 not a draft.
     */
    public function publish(Request $request, int $id): JsonResponse
    {
        $survey = $this->load($id);
        if (!$survey->isEditable()) {
            return response()->json(['message' => 'The survey is already published.', 'error_code' => 'SURVEY_NOT_DRAFT'], 409);
        }
        $problems = SurveyStructure::problems($survey);
        if ($survey->closes_at !== null && !$survey->closes_at->isFuture()) {
            $problems[] = 'closes_at';
        }
        if ($problems !== []) {
            return response()->json(['message' => 'The survey is not complete.', 'error_code' => 'SURVEY_INCOMPLETE', 'problems' => $problems], 422);
        }
        $survey->forceFill(['status' => Survey::STATUS_PUBLISHED, 'published_at' => Carbon::now(), 'closed_at' => null])->save();
        $this->log($request, 'survey_published', "Survey \"{$survey->title}\" (ID: {$survey->id}) was published.", $survey);

        return $this->respond(new SurveyResource($this->load($id)));
    }

    /**
     * @description Closes a published survey (it stops taking answers; the results stay).
     * @param Request $request
     * @param int $id
     * @return JsonResponse The survey; 409 a draft.
     */
    public function close(Request $request, int $id): JsonResponse
    {
        $survey = Survey::findOrFail($id);
        if ($survey->isEditable()) {
            return response()->json(['message' => 'A draft cannot be closed.', 'error_code' => 'SURVEY_DRAFT'], 409);
        }
        if ($survey->status !== Survey::STATUS_CLOSED) {
            $survey->forceFill(['status' => Survey::STATUS_CLOSED, 'closed_at' => Carbon::now()])->save();
            $this->log($request, 'survey_closed', "Survey \"{$survey->title}\" (ID: {$survey->id}) was closed.", $survey);
        }

        return $this->respond(new SurveyResource($this->load($id)));
    }

    /**
     * @description Opens a closed survey (also one past its closing date) again.
     * @param Request $request closes_at? (a new closing date in the future, or null = without one)
     * @param int $id
     * @return JsonResponse The survey; 409 a draft; 422 a closing date not in the future.
     */
    public function reopen(Request $request, int $id): JsonResponse
    {
        $request->validate(['closes_at' => 'sometimes|nullable|date']);
        $survey = Survey::findOrFail($id);
        if ($survey->isEditable()) {
            return response()->json(['message' => 'A draft is opened by publishing it.', 'error_code' => 'SURVEY_DRAFT'], 409);
        }
        $closesAt = $request->has('closes_at') ? AppTime::parse($request->input('closes_at'), AppTime::zone($request)) : $survey->closes_at;
        if ($closesAt !== null && !$closesAt->isFuture()) {
            throw ValidationException::withMessages(['closes_at' => ['Set a closing date in the future or remove it.']]);
        }
        $survey->forceFill(['status' => Survey::STATUS_PUBLISHED, 'closes_at' => $closesAt, 'closed_at' => null])->save();
        $this->log($request, 'survey_reopened', "Survey \"{$survey->title}\" (ID: {$survey->id}) was opened again.", $survey);

        return $this->respond(new SurveyResource($this->load($id)));
    }

    /**
     * @description A copy as a new draft: the texts and the questions, no responses, no closing date.
     * @param Request $request
     * @param int $id
     * @return JsonResponse 201 with the copy.
     */
    public function duplicate(Request $request, int $id): JsonResponse
    {
        $source = $this->load($id);
        if (Survey::count() >= (int) config('surveys.max_surveys')) {
            throw ValidationException::withMessages(['id' => ['The most surveys were reached.']]);
        }
        $copy = DB::transaction(function () use ($source) {
            $titles = $this->copyTitles((array) $source->title_i18n);
            $copy = Survey::create([
                'slug' => $this->freeSlug($source->slug),
                'status' => Survey::STATUS_DRAFT,
                'visibility' => $source->visibility,
                'title_i18n' => $titles,
                'description_i18n' => $source->description_i18n,
                'thank_you_i18n' => $source->thank_you_i18n,
            ]);
            SurveyStructure::copy($source, $copy);

            return $copy;
        });
        $this->log($request, 'survey_duplicated', "Survey \"{$source->title}\" (ID: {$source->id}) was duplicated as ID {$copy->id}.", $copy);

        return $this->respond(new SurveyResource($this->load($copy->id)), 201);
    }

    /**
     * @description A new secret link (the old one stops working).
     * @param Request $request
     * @param int $id
     * @return JsonResponse The survey.
     */
    public function regenerateToken(Request $request, int $id): JsonResponse
    {
        $survey = Survey::findOrFail($id);
        $survey->forceFill(['link_token' => Survey::newToken()])->save();
        $this->log($request, 'survey_link_regenerated', "New link of the survey \"{$survey->title}\" (ID: {$survey->id}) - the old one no longer works.", $survey);

        return $this->respond(new SurveyResource($this->load($id)));
    }

    /**
     * @description Deletes a survey with its responses.
     * @param Request $request
     * @param int $id
     * @return JsonResponse { deleted: true }
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $survey = Survey::withCount('responses')->findOrFail($id);
        if ($this->isProtected($survey)) {
            return response()->json(['message' => 'Close the survey before deleting it with its responses.', 'error_code' => 'SURVEY_OPEN_WITH_RESPONSES'], 409);
        }
        $this->deleteSurvey($request, $survey);

        return $this->respond(['deleted' => true]);
    }

    /**
     * @description Deletes several surveys at once (the selection of the list).
     * @param Request $request ids (1-200 integers)
     * @return JsonResponse { deleted_count, skipped_count, requested }
     */
    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']]);
        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));
        $deleted = 0;
        foreach (Survey::query()->withCount('responses')->whereIn('id', $ids)->get() as $survey) {
            if ($this->isProtected($survey)) {
                continue;
            }
            $this->deleteSurvey($request, $survey);
            $deleted++;
        }

        return $this->respond(['deleted_count' => $deleted, 'skipped_count' => count($ids) - $deleted, 'requested' => count($ids)]);
    }

    /**
     * @description The preview: exactly what the public page gets, in any state.
     * @param Request $request lang
     * @param int $id
     * @return JsonResponse
     */
    public function preview(Request $request, int $id): JsonResponse
    {
        $survey = $this->load($id);
        $lang = SurveysLanguage::known($request->input('lang')) ?? SurveysLanguage::PRIMARY;

        return $this->respond(SurveyPublicController::payload($survey, $lang) + ['preview' => true]);
    }

    /**
     * @description The texts of one language as the JSON file.
     * @param Request $request lang (a language of the surveys)
     * @param int $id
     * @return JsonResponse The file (downloaded by the administration).
     */
    public function exportTexts(Request $request, int $id): JsonResponse
    {
        $lang = $this->language($request);

        return response()->json(SurveyTexts::export($this->load($id), $lang), 200, [
            'Content-Disposition' => 'attachment; filename="survey-' . $id . '-' . $lang . '.json"',
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /**
     * @description Writes the texts of a JSON file into a language of a draft.
     * @param Request $request lang, file (a .json upload) or texts (the decoded object)
     * @param int $id
     * @return JsonResponse { imported, survey }; 409 not a draft; 422 a wrong file.
     */
    public function importTexts(Request $request, int $id): JsonResponse
    {
        $lang = $this->language($request);
        $survey = $this->load($id);
        if (!$survey->isEditable()) {
            return response()->json(['message' => 'A published survey cannot be changed - duplicate it.', 'error_code' => 'SURVEY_LOCKED'], 409);
        }
        $request->validate([
            'file' => 'required_without:texts|file|max:' . (self::MAX_TEXTS_FILE / 1024),
            'texts' => 'required_without:file|array',
        ]);
        $file = $request->input('texts');
        if ($request->hasFile('file')) {
            $file = json_decode((string) file_get_contents($request->file('file')->getRealPath()), true);
        }
        if (!is_array($file)) {
            throw ValidationException::withMessages(['file' => ['The file is not valid JSON.']]);
        }
        $count = SurveyTexts::import($survey, $lang, $file);
        $survey->touch();
        $this->log($request, 'survey_texts_imported', "Texts of the language {$lang} were imported into the survey \"{$survey->title}\" (ID: {$survey->id}) - {$count} texts.", $survey);

        return $this->respond(['imported' => $count, 'survey' => new SurveyResource($this->load($id))]);
    }

    /**
     * @description An open survey with responses is never deleted at once - closing it first (UX
     *   audit B11: one wrong click would delete the answers being collected).
     * @param Survey $survey With responses_count.
     * @return bool
     */
    private function isProtected(Survey $survey): bool
    {
        return $survey->isOpen() && (int) $survey->responses_count > 0;
    }

    /**
     * @description The titles of a copy: "Title (2)", "Title (3)" … - the number of a copy of a copy
     *   is replaced, never added (UX audit B3); the first free number of the Czech title for every
     *   language.
     * @param array<string, string> $titles Titles of the source per language.
     * @return array<string, string>
     */
    private function copyTitles(array $titles): array
    {
        $base = fn (string $title) => trim((string) preg_replace('/\s\(\d+\)$/u', '', $title));
        $czech = $base((string) ($titles[SurveysLanguage::PRIMARY] ?? ''));
        $n = 2;
        while (Survey::where('title', Str::limit($czech, 190, '') . " ({$n})")->exists()) {
            $n++;
        }
        foreach ($titles as $code => $title) {
            $titles[$code] = Str::limit($base((string) $title), 190, '') . " ({$n})";
        }

        return $titles;
    }

    /**
     * @description A survey with its structure and counts.
     * @param int $id
     * @return Survey
     */
    private function load(int $id): Survey
    {
        return Survey::with('sections.questions.options')->withCount(['responses', 'questions'])->findOrFail($id);
    }

    /**
     * @description Filters the list by the effective state (a published survey past its closing
     *   date counts as closed).
     * @param Builder $query
     * @param string $status
     * @return void
     */
    private function whereEffectiveStatus(Builder $query, string $status): void
    {
        $now = Carbon::now();
        match ($status) {
            Survey::STATUS_DRAFT => $query->where('status', Survey::STATUS_DRAFT),
            Survey::STATUS_PUBLISHED => $query->where('status', Survey::STATUS_PUBLISHED)
                ->where(fn (Builder $q) => $q->whereNull('closes_at')->orWhere('closes_at', '>', $now)),
            Survey::STATUS_CLOSED => $query->where(fn (Builder $q) => $q->where('status', Survey::STATUS_CLOSED)
                ->orWhere(fn (Builder $p) => $p->where('status', Survey::STATUS_PUBLISHED)->where('closes_at', '<=', $now))),
            default => null,
        };
    }

    /**
     * @description The language of a texts request (any language of the surveys).
     * @param Request $request
     * @return string
     */
    private function language(Request $request): string
    {
        $lang = SurveysLanguage::known($request->input('lang'));
        if ($lang === null) {
            throw ValidationException::withMessages(['lang' => ['The surveys have no such language.']]);
        }

        return $lang;
    }

    /**
     * @description Deletes a survey (its sections, questions, responses and answers go with it).
     * @param Request $request
     * @param Survey $survey
     * @return void
     */
    private function deleteSurvey(Request $request, Survey $survey): void
    {
        $responses = $survey->responses()->count();
        $survey->delete();
        $this->logAction($request, SurveyLog::class, 'survey_deleted', 'Survey',
            "Survey \"{$survey->title}\" (ID: {$survey->id}) was deleted with {$responses} responses.", $survey->id, 'Survey');
    }

    /**
     * @description One log row of a survey.
     * @param Request $request
     * @param string $event
     * @param string $description
     * @param Survey $survey
     * @return void
     */
    private function log(Request $request, string $event, string $description, Survey $survey): void
    {
        $this->logAction($request, SurveyLog::class, $event, 'Survey', $description, $survey->id, 'Survey');
    }

    /**
     * @description A free slug of a title.
     * @param string $title
     * @return string
     */
    private function freeSlug(string $title): string
    {
        $base = rtrim(Str::limit(Str::slug($title), 100, ''), '-') ?: 'dotaznik';
        if (in_array($base, self::RESERVED_SLUGS, true)) {
            $base = "dotaznik-{$base}";
        }
        $slug = $base;
        for ($n = 2; Survey::where('slug', $slug)->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }
}
