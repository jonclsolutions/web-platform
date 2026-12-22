<?php
/**
 * @file SurveySection.php
 * @path app/Apps/Surveys/Models/SurveySection.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A section (page) of a survey: its title and description per language, its questions
 *   and where the respondent goes after it (the next section, a later section or the end).
 */

namespace App\Apps\Surveys\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int                   $id
 * @property int                   $survey_id
 * @property int                   $sort_order
 * @property array<string, string> $title_i18n
 * @property array<string, string> $description_i18n
 * @property int|null              $next_section_id
 * @property bool                  $next_is_end
 */
class SurveySection extends Model
{
    /** @description Texts per language: column => [max length, multi-line]. */
    public const TEXTS = ['title_i18n' => [200, false], 'description_i18n' => [2000, true]];

    protected $table = 'survey_sections';

    protected $fillable = ['survey_id', 'sort_order', 'title_i18n', 'description_i18n', 'next_section_id', 'next_is_end'];

    protected $casts = [
        'title_i18n' => 'array',
        'description_i18n' => 'array',
        'next_is_end' => 'boolean',
        'sort_order' => 'integer',
    ];

    /** @return HasMany<SurveyQuestion> */
    public function questions(): HasMany
    {
        return $this->hasMany(SurveyQuestion::class, 'section_id')->orderBy('sort_order')->orderBy('id');
    }
}
