<?php
/**
 * @file Survey.php
 * @path app/Apps/Surveys/Models/Survey.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A survey of JS Dotazníky: its state (draft → published → closed), visibility (public
 *   at /survey/{slug} or only with the secret link /survey/link/{token}), closing date, texts per
 *   language and its sections, questions and responses.
 * @note A published survey is locked (its questions never change - the answers keep their meaning);
 *   only its closing date and state can change. A published one past its closing date counts as
 *   closed (isOpen()).
 * @note Author of the record (issue #82): HasAuthorship.
 */

namespace App\Apps\Surveys\Models;

use App\Apps\Surveys\Support\SurveysLanguage;
use App\Models\Concerns\HasAuthorship;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int                   $id
 * @property string                $slug
 * @property string                $link_token
 * @property string                $status        draft | published | closed
 * @property string                $visibility    public | link
 * @property string                $title         Czech title (lists, search, logs).
 * @property array<string, string> $title_i18n
 * @property array<string, string> $description_i18n
 * @property array<string, string> $thank_you_i18n
 * @property Carbon|null           $closes_at
 * @property Carbon|null           $published_at
 * @property Carbon|null           $closed_at
 */
class Survey extends Model
{
    use HasAuthorship;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_CLOSED = 'closed';
    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_CLOSED];

    public const VISIBILITY_PUBLIC = 'public';
    public const VISIBILITY_LINK = 'link';

    /** @description Texts of the survey per language: column => [max length, multi-line]. */
    public const TEXTS = [
        'title_i18n' => [200, false],
        'description_i18n' => [3000, true],
        'thank_you_i18n' => [1000, true],
    ];

    protected $table = 'surveys';

    protected $fillable = [
        'slug', 'status', 'visibility', 'title', 'title_i18n', 'description_i18n', 'thank_you_i18n',
        'closes_at', 'published_at', 'closed_at',
    ];

    protected $hidden = ['link_token'];

    protected $casts = [
        'title_i18n' => 'array',
        'description_i18n' => 'array',
        'thank_you_i18n' => 'array',
        'closes_at' => 'datetime',
        'published_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $survey): void {
            $survey->link_token = $survey->link_token ?: self::newToken();
        });
        static::saving(function (self $survey): void {
            // the Czech title is the copy of the lists, the search and the logs
            if ($survey->isDirty('title_i18n')) {
                $czech = ($survey->title_i18n ?? [])[SurveysLanguage::PRIMARY] ?? '';
                $survey->title = Str::limit(is_string($czech) && $czech !== '' ? $czech : (string) (array_values(array_filter((array) $survey->title_i18n))[0] ?? ''), 200, '');
            }
        });
    }

    /** @description A new secret token of the link (48 url-safe characters). */
    public static function newToken(): string
    {
        return Str::random(48);
    }

    /** @return HasMany<SurveySection> */
    public function sections(): HasMany
    {
        return $this->hasMany(SurveySection::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<SurveyQuestion> */
    public function questions(): HasMany
    {
        return $this->hasMany(SurveyQuestion::class);
    }

    /** @return HasMany<SurveyResponse> */
    public function responses(): HasMany
    {
        return $this->hasMany(SurveyResponse::class);
    }

    /** @description Whether the questions may still change (a draft only). */
    public function isEditable(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    /**
     * @description Whether the survey takes answers now: published and not past its closing date.
     * @return bool
     */
    public function isOpen(): bool
    {
        return $this->status === self::STATUS_PUBLISHED && ($this->closes_at === null || $this->closes_at->isFuture());
    }

    /** @description Minutes after the closing date a form opened before it is still taken (UX audit A2). */
    public const CLOSING_GRACE_MINUTES = 30;

    /**
     * @description Whether a response is taken now: an open survey, or one that reached its closing
     *   date at most CLOSING_GRACE_MINUTES ago (the respondent opened the form before it closed and
     *   must not lose the answers). A survey closed by hand takes nothing.
     * @return bool
     */
    public function acceptsResponses(): bool
    {
        return $this->isOpen() || ($this->status === self::STATUS_PUBLISHED && $this->closes_at !== null
            && $this->closes_at->copy()->addMinutes(self::CLOSING_GRACE_MINUTES)->isFuture());
    }

    /**
     * @description The state for the lists: a published survey past its closing date is closed.
     * @return string draft | published | closed
     */
    public function effectiveStatus(): string
    {
        return $this->status === self::STATUS_PUBLISHED && !$this->isOpen() ? self::STATUS_CLOSED : $this->status;
    }

    /**
     * @description A text of the survey in a language (Czech when it misses).
     * @param string $column Column `*_i18n`.
     * @param string $lang Language code.
     * @return string
     */
    public function text(string $column, string $lang): string
    {
        return SurveysLanguage::pick((array) ($this->{$column} ?? []), $lang);
    }
}
