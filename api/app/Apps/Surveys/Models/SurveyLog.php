<?php
/**
 * @file SurveyLog.php
 * @path app/Apps/Surveys/Models/SurveyLog.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The audit log of JS Dotazníky (surveys_logs) - the shared columns and behaviour of
 *   every log of the platform (AuditLog) with its own event types of the changes of data.
 * @dependencies AuditLog.
 */

namespace App\Apps\Surveys\Models;

use App\Models\Core\AuditLog;

final class SurveyLog extends AuditLog
{
    protected $table = 'surveys_logs';

    /** @description Changes of data of the surveys (not the maintenance or the errors). */
    public const SURVEY_CHANGE_EVENTS = [
        'survey_created', 'survey_updated', 'survey_deleted', 'survey_duplicated', 'survey_published',
        'survey_closed', 'survey_reopened', 'survey_texts_imported', 'survey_link_regenerated',
        'responses_deleted', 'footer_updated',
    ];

    /**
     * @description The shared changes and those of the surveys.
     * @return array<int, string>
     */
    public static function changeEvents(): array
    {
        return [...parent::CHANGE_EVENTS, ...self::SURVEY_CHANGE_EVENTS];
    }
}
