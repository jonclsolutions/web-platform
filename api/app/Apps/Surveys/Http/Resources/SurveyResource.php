<?php
/**
 * @file SurveyResource.php
 * @path app/Apps/Surveys/Http/Resources/SurveyResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A survey for the administration: state (the stored one and the effective one - a
 *   published survey past its closing date is closed), visibility, the texts in every language,
 *   the public address, the secret link (only for a manager of the surveys), the number of
 *   responses and questions, the times and the author. The structure (sections) when loaded.
 * @dependencies Survey, SurveyStructure, WithAuthorship, AccountAuthority, AppTime.
 */

namespace App\Apps\Surveys\Http\Resources;

use App\Apps\Surveys\Models\Survey;
use App\Apps\Surveys\Support\SurveyStructure;
use App\Http\Resources\Concerns\WithAuthorship;
use App\Models\User;
use App\Support\Auth\AccountAuthority;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Survey
 */
class SurveyResource extends JsonResource
{
    use WithAuthorship;

    /** @description Permission that sees the secret link. */
    public const MANAGE_PERMISSION = 'surveys-manage';

    /** @description Request attribute caching mayManage(). */
    private const MANAGE_KEY = 'surveys.manage';

    /**
     * @description The survey.
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $base = rtrim((string) config('app.frontend_url', ''), '/');

        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'status' => $this->status,
            'effective_status' => $this->effectiveStatus(),
            'visibility' => $this->visibility,
            'is_editable' => $this->isEditable(),
            'title_i18n' => (object) ($this->title_i18n ?? []),
            'description_i18n' => (object) ($this->description_i18n ?? []),
            'thank_you_i18n' => (object) ($this->thank_you_i18n ?? []),
            'closes_at' => AppTime::api($this->closes_at),
            'published_at' => AppTime::api($this->published_at),
            'closed_at' => AppTime::api($this->closed_at),
            'public_url' => $this->visibility === Survey::VISIBILITY_PUBLIC ? "{$base}/survey/{$this->slug}" : null,
            'link_url' => $this->when(self::mayManage($request), fn () => "{$base}/survey/link/{$this->link_token}"),
            'responses_count' => $this->when(isset($this->responses_count), fn () => (int) $this->responses_count),
            'questions_count' => $this->when(isset($this->questions_count), fn () => (int) $this->questions_count),
            'sections' => $this->when($this->relationLoaded('sections'), fn () => SurveyStructure::forAdmin($this->resource)),
            'created_at' => AppTime::api($this->created_at),
            'updated_at' => AppTime::api($this->updated_at),
        ] + $this->authorshipFields($request);
    }

    /**
     * @description Whether the user manages the surveys (gets the secret link) - once per request.
     * @param Request $request
     * @return bool
     */
    public static function mayManage(Request $request): bool
    {
        if (!$request->attributes->has(self::MANAGE_KEY)) {
            $user = $request->user();
            $request->attributes->set(self::MANAGE_KEY, $user instanceof User
                && (AccountAuthority::isSysadmin($user) || in_array(self::MANAGE_PERMISSION, $user->permissions, true)));
        }

        return (bool) $request->attributes->get(self::MANAGE_KEY);
    }
}
