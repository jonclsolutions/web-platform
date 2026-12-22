<?php
/**
 * @file SurveyAnswer.php
 * @path app/Apps/Surveys/Models/SurveyAnswer.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The answer of one question in a response: the text, the number, the date (Y-m-d) or
 *   the ids of the chosen options (`value`, JSON) and the own text of "Other…".
 */

namespace App\Apps\Surveys\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int         $id
 * @property int         $response_id
 * @property int         $question_id
 * @property mixed       $value
 * @property string|null $other_text
 */
class SurveyAnswer extends Model
{
    public $timestamps = false;

    protected $table = 'survey_answers';

    protected $fillable = ['response_id', 'question_id', 'value', 'other_text'];

    protected $casts = ['value' => 'json'];
}
