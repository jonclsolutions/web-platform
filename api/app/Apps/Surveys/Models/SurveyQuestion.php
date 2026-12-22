<?php
/**
 * @file SurveyQuestion.php
 * @path app/Apps/Surveys/Models/SurveyQuestion.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A question of a survey: its type, whether it is required, its title and help text per
 *   language, the choices of a choice question (with "Other…" when allowed) and the range and end
 *   labels of a scale.
 */

namespace App\Apps\Surveys\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int                   $id
 * @property int                   $survey_id
 * @property int                   $section_id
 * @property int                   $sort_order
 * @property string                $type
 * @property bool                  $is_required
 * @property bool                  $allow_other
 * @property array<string, string> $title_i18n
 * @property array<string, string> $help_i18n
 * @property int|null              $scale_min
 * @property int|null              $scale_max
 * @property string|null           $range_min  Lowest number / first day (Y-m-d) of a number / date question.
 * @property string|null           $range_max  Highest number / last day.
 * @property array<string, string> $scale_min_label_i18n
 * @property array<string, string> $scale_max_label_i18n
 */
class SurveyQuestion extends Model
{
    public const TYPE_SHORT = 'short_text';
    public const TYPE_LONG = 'long_text';
    public const TYPE_SINGLE = 'single';
    public const TYPE_MULTIPLE = 'multiple';
    public const TYPE_SELECT = 'select';
    public const TYPE_SCALE = 'scale';
    public const TYPE_NUMBER = 'number';
    public const TYPE_DATE = 'date';
    public const TYPE_EMAIL = 'email';

    public const TYPES = [
        self::TYPE_SHORT, self::TYPE_LONG, self::TYPE_SINGLE, self::TYPE_MULTIPLE, self::TYPE_SELECT,
        self::TYPE_SCALE, self::TYPE_NUMBER, self::TYPE_DATE, self::TYPE_EMAIL,
    ];

    /** @description Types with choices (options; "Other…" allowed). */
    public const CHOICE_TYPES = [self::TYPE_SINGLE, self::TYPE_MULTIPLE, self::TYPE_SELECT];

    /** @description Types whose answer may jump to another section (one answer only). */
    public const JUMP_TYPES = [self::TYPE_SINGLE, self::TYPE_SELECT];

    /** @description Texts per language: column => [max length, multi-line]. */
    public const TEXTS = [
        'title_i18n' => [500, false],
        'help_i18n' => [1000, true],
        'scale_min_label_i18n' => [60, false],
        'scale_max_label_i18n' => [60, false],
    ];

    protected $table = 'survey_questions';

    protected $fillable = [
        'survey_id', 'section_id', 'sort_order', 'type', 'is_required', 'allow_other', 'title_i18n', 'help_i18n',
        'scale_min', 'scale_max', 'range_min', 'range_max', 'scale_min_label_i18n', 'scale_max_label_i18n',
    ];

    protected $casts = [
        'is_required' => 'boolean',
        'allow_other' => 'boolean',
        'title_i18n' => 'array',
        'help_i18n' => 'array',
        'scale_min_label_i18n' => 'array',
        'scale_max_label_i18n' => 'array',
        'scale_min' => 'integer',
        'scale_max' => 'integer',
        'sort_order' => 'integer',
    ];

    /** @return HasMany<SurveyOption> */
    public function options(): HasMany
    {
        return $this->hasMany(SurveyOption::class, 'question_id')->orderBy('sort_order')->orderBy('id');
    }

    /** @description Whether the question has choices. */
    public function hasChoices(): bool
    {
        return in_array($this->type, self::CHOICE_TYPES, true);
    }

    /** @return HasMany<SurveyAnswer> */
    public function answers(): HasMany
    {
        return $this->hasMany(SurveyAnswer::class, 'question_id');
    }
}
