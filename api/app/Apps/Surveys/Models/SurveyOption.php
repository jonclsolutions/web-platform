<?php
/**
 * @file SurveyOption.php
 * @path app/Apps/Surveys/Models/SurveyOption.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A choice of a choice question: its label per language and the jump of this answer (a
 *   later section or the end; single choice and list only).
 */

namespace App\Apps\Surveys\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int                   $id
 * @property int                   $question_id
 * @property int                   $sort_order
 * @property array<string, string> $label_i18n
 * @property int|null              $go_to_section_id
 * @property bool                  $go_to_end
 */
class SurveyOption extends Model
{
    /** @description Texts per language: column => [max length, multi-line]. */
    public const TEXTS = ['label_i18n' => [300, false]];

    protected $table = 'survey_options';

    protected $fillable = ['question_id', 'sort_order', 'label_i18n', 'go_to_section_id', 'go_to_end'];

    protected $casts = [
        'label_i18n' => 'array',
        'go_to_end' => 'boolean',
        'sort_order' => 'integer',
    ];
}
