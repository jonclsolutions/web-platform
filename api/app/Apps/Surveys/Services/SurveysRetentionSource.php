<?php
/**
 * @file SurveysRetentionSource.php
 * @path app/Apps/Surveys/Services/SurveysRetentionSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Retention of JS Dotazníky (GDPR storage limitation), set in Core → Právní dokumenty:
 *   - `survey_responses` (default 365 days): a response older than the period is deleted with its
 *     answers (an answer may hold what the respondent typed about himself - an e-mail, a name).
 *     Off (no period) = kept until deleted by hand.
 *   - its audit log (surveys_logs) is deleted by the core `audit_logs` period.
 * @dependencies SurveyResponse, SurveyLog.
 */

namespace App\Apps\Surveys\Services;

use App\Apps\Surveys\Models\SurveyLog;
use App\Apps\Surveys\Models\SurveyResponse;
use App\Services\Retention\RetentionSource;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final class SurveysRetentionSource implements RetentionSource
{
    /** @description Data key of the responses. */
    public const RESPONSES = 'survey_responses';

    /** @description Default period of the responses (days after they were sent). */
    public const DEFAULT_DAYS = 365;

    /** @description See RetentionSource::defaults(). */
    public function defaults(): array
    {
        return [self::RESPONSES => self::DEFAULT_DAYS];
    }

    /**
     * @description See RetentionSource::purge() - deletes the responses sent before the cut-off
     *   (their answers by the foreign key).
     * @param string $key survey_responses.
     * @param Carbon $cutoff
     * @return int Number of deleted responses.
     */
    public function purge(string $key, Carbon $cutoff): int
    {
        if ($key !== self::RESPONSES) {
            throw new InvalidArgumentException("Unknown surveys retention key: {$key}");
        }

        return SurveyResponse::query()->where('created_at', '<', $cutoff)->delete();
    }

    /** @description See RetentionSource::auditLogModels(). */
    public function auditLogModels(): array
    {
        return [SurveyLog::class];
    }

    /** @description See RetentionSource::cleanUp() - nothing (no technical data is stored). */
    public function cleanUp(): array
    {
        return [];
    }
}
