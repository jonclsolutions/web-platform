<?php
/**
 * @file SurveyLogController.php
 * @path app/Apps/Surveys/Http/Controllers/SurveyLogController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The audit log of JS Dotazníky - the shared list and detail of every log (AuditLogController).
 * @dependencies AuditLogController, SurveyLog.
 */

namespace App\Apps\Surveys\Http\Controllers;

use App\Apps\Surveys\Models\SurveyLog;
use App\Http\Controllers\Api\AuditLogController;

class SurveyLogController extends AuditLogController
{
    /** @description See AuditLogController::model(). */
    protected function model(): string
    {
        return SurveyLog::class;
    }
}
