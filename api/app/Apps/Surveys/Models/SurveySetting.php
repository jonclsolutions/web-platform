<?php
/**
 * @file SurveySetting.php
 * @path app/Apps/Surveys/Models/SurveySetting.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Settings of JS Dotazníky (one row, surveys_settings): the maintenance switch of the
 *   public survey pages with its message and the copyright line of their footer.
 */

namespace App\Apps\Surveys\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int         $id
 * @property bool        $is_surveys_active
 * @property string|null $maintenance_message
 * @property bool        $show_footer_copyright
 */
class SurveySetting extends Model
{
    protected $table = 'surveys_settings';

    /** @description Cache of the row for the public middleware (forgotten on every change). */
    public const ACTIVE_CACHE_KEY = 'site_setting_active_surveys';

    protected $fillable = ['is_surveys_active', 'maintenance_message', 'show_footer_copyright'];

    protected $attributes = ['is_surveys_active' => true, 'show_footer_copyright' => true];

    protected $casts = [
        'is_surveys_active' => 'boolean',
        'show_footer_copyright' => 'boolean',
    ];

    /**
     * @description The settings row (created when missing).
     * @return self
     */
    public static function current(): self
    {
        return self::query()->firstOrCreate([]);
    }
}
