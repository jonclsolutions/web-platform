<?php
/**
 * @file SurveyPublicController.php
 * @path app/Apps/Surveys/Http/Controllers/SurveyPublicController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The public surveys (no sign-in): the list of the open public ones, one survey by its slug (a public one) or by its
 *   secret link (any visibility), and a response to it.
 *   - a draft or an unknown address: 404 (the drafts are seen only in the preview of the
 *     administration);
 *   - a closed survey (also one past its closing date): `{ closed: true, title }` - the page tells
 *     the respondent politely instead of an error;
 *   - an open one: its texts and questions in the language of the request (Czech when a text misses).
 * @note The responses are anonymous: only the answers, the language and the time spent are stored -
 *   no IP, no account, no cookie (GDPR: the survey collects personal data only when the respondent
 *   types them into an answer).
 * @dependencies Survey, SurveyResponse, SurveyAnswer, SurveyStructure, SurveyFlow, SurveysLanguage.
 */

namespace App\Apps\Surveys\Http\Controllers;

use App\Apps\Surveys\Models\Survey;
use App\Apps\Surveys\Models\SurveyAnswer;
use App\Apps\Surveys\Models\SurveyResponse;
use App\Apps\Surveys\Support\SurveyFlow;
use App\Apps\Surveys\Support\SurveysLanguage;
use App\Apps\Surveys\Support\SurveyStructure;
use App\Http\Controllers\Controller;
use App\Support\Time\AppTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SurveyPublicController extends Controller
{
    /** @description Longest time of filling stored (seconds) - longer = the tab was left open. */
    private const MAX_DURATION = 86400;

    /** @description Shape of a secret link token. */
    private const TOKEN_PATTERN = '/^[A-Za-z0-9]{20,64}$/';

    /**
     * @description The open public surveys (the page /survey): newest first, their texts in the
     *   language of the request; a link-only survey never.
     * @param Request $request lang
     * @return JsonResponse [{ slug, title, description, closes_at, questions }]
     */
    public function index(Request $request): JsonResponse
    {
        $lang = SurveysLanguage::of($request->input('lang'));
        $surveys = Survey::query()->withCount('questions')
            ->where('visibility', Survey::VISIBILITY_PUBLIC)->where('status', Survey::STATUS_PUBLISHED)
            ->where(fn ($query) => $query->whereNull('closes_at')->orWhere('closes_at', '>', now()))
            ->orderByDesc('published_at')->limit(100)->get();

        return $this->respond($surveys->map(fn (Survey $survey) => [
            'slug' => $survey->slug,
            'title' => $survey->text('title_i18n', $lang),
            'description' => $survey->text('description_i18n', $lang),
            'closes_at' => AppTime::api($survey->closes_at),
            'questions' => (int) $survey->questions_count,
        ])->values()->all());
    }

    /**
     * @description A public survey by its slug.
     * @param Request $request lang
     * @param string $slug
     * @return JsonResponse
     */
    public function show(Request $request, string $slug): JsonResponse
    {
        return $this->answer($this->bySlug($slug), SurveysLanguage::of($request->input('lang')));
    }

    /**
     * @description A survey by its secret link.
     * @param Request $request lang
     * @param string $token
     * @return JsonResponse
     */
    public function showLink(Request $request, string $token): JsonResponse
    {
        return $this->answer($this->byToken($token), SurveysLanguage::of($request->input('lang')));
    }

    /**
     * @description A response to a public survey.
     * @param Request $request lang, answers {question id: value}, other {question id: text}, duration
     * @param string $slug
     * @return JsonResponse
     */
    public function submit(Request $request, string $slug): JsonResponse
    {
        return $this->store($request, $this->bySlug($slug));
    }

    /**
     * @description A response through the secret link.
     * @param Request $request
     * @param string $token
     * @return JsonResponse
     */
    public function submitLink(Request $request, string $token): JsonResponse
    {
        return $this->store($request, $this->byToken($token));
    }

    /**
     * @description The public shape of a survey (also the preview of the administration).
     * @param Survey $survey With its structure.
     * @param string $lang
     * @return array<string, mixed>
     */
    public static function payload(Survey $survey, string $lang): array
    {
        return [
            'closed' => false,
            'slug' => $survey->slug,
            'lang' => $lang,
            'title' => $survey->text('title_i18n', $lang),
            'description' => $survey->text('description_i18n', $lang),
            'thank_you' => $survey->text('thank_you_i18n', $lang),
            'closes_at' => AppTime::api($survey->closes_at),
            'sections' => SurveyStructure::forPublic($survey, $lang),
        ];
    }

    /**
     * @description The answer of a survey: closed, or the whole shape.
     * @param Survey $survey
     * @param string $lang
     * @return JsonResponse
     */
    private function answer(Survey $survey, string $lang): JsonResponse
    {
        if (!$survey->isOpen()) {
            return $this->respond(['closed' => true, 'slug' => $survey->slug, 'lang' => $lang, 'title' => $survey->text('title_i18n', $lang)]);
        }

        return $this->respond(self::payload($survey, $lang));
    }

    /**
     * @description Stores a response (all answers in one transaction).
     * @param Request $request
     * @param Survey $survey
     * @return JsonResponse 201 { thank_you }; 409 SURVEY_CLOSED; 422 the answers.
     */
    private function store(Request $request, Survey $survey): JsonResponse
    {
        $request->validate([
            'lang' => 'sometimes|nullable|string|max:10',
            'answers' => 'present|array|max:' . config('surveys.max_questions'),
            'other' => 'sometimes|array|max:' . config('surveys.max_questions'),
            'duration' => 'sometimes|nullable|integer|min:0',
        ]);
        if (!$survey->acceptsResponses()) {
            return response()->json(['message' => 'The survey is closed.', 'error_code' => 'SURVEY_CLOSED'], 409);
        }
        $lang = SurveysLanguage::of($request->input('lang'));
        $answers = SurveyFlow::check($survey, (array) $request->input('answers', []), (array) $request->input('other', []));
        $duration = $request->filled('duration') ? (int) $request->input('duration') : null;

        DB::transaction(function () use ($survey, $lang, $answers, $duration) {
            $response = SurveyResponse::create([
                'survey_id' => $survey->id,
                'lang' => $lang,
                'duration_seconds' => $duration !== null && $duration <= self::MAX_DURATION ? $duration : null,
            ]);
            foreach ($answers as $answer) {
                SurveyAnswer::create($answer + ['response_id' => $response->id]);
            }
        });

        return $this->respond(['thank_you' => $survey->text('thank_you_i18n', $lang)], 201);
    }

    /**
     * @description A published or closed PUBLIC survey by its slug (404 otherwise).
     * @param string $slug
     * @return Survey
     */
    private function bySlug(string $slug): Survey
    {
        return Survey::with('sections.questions.options')
            ->where('slug', $slug)
            ->where('visibility', Survey::VISIBILITY_PUBLIC)
            ->where('status', '!=', Survey::STATUS_DRAFT)
            ->firstOrFail();
    }

    /**
     * @description A published or closed survey by its secret link (404 otherwise).
     * @param string $token
     * @return Survey
     */
    private function byToken(string $token): Survey
    {
        abort_unless(preg_match(self::TOKEN_PATTERN, $token) === 1, 404);

        return Survey::with('sections.questions.options')
            ->where('link_token', $token)
            ->where('status', '!=', Survey::STATUS_DRAFT)
            ->firstOrFail();
    }
}
