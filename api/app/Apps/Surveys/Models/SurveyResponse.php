<?php
/**
 * @file SurveyResponse.php
 * @path app/Apps/Surveys/Models/SurveyResponse.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description An anonymous response to a survey: the language, the time and how long the filling
 *   took; its answers. Nothing that identifies the respondent is stored (no IP address).
 */

namespace App\Apps\Surveys\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int      $id
 * @property int      $survey_id
 * @property string   $lang
 * @property int|null $duration_seconds
 */
class SurveyResponse extends Model
{
    protected $table = 'survey_responses';

    protected $fillable = ['survey_id', 'lang', 'duration_seconds'];

    protected $casts = ['duration_seconds' => 'integer'];

    /** @return HasMany<SurveyAnswer> */
    public function answers(): HasMany
    {
        return $this->hasMany(SurveyAnswer::class, 'response_id');
    }

    /** @return BelongsTo<Survey, self> */
    public function survey(): BelongsTo
    {
        return $this->belongsTo(Survey::class);
    }
}
