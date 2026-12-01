<?php
/**
 * @file CoreNotificationSource.php
 * @path app/Services/Notifications/CoreNotificationSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Notifications of the core: new security events (a new suspicious activity; more
 * occurrences of one already recorded event are not new) and the texts of the company profile
 * missing in a language (core_company_texts_missing - the tagline: orange for
 * the languages visitors see, `preparing` grey for the switched-off ones; for the admins who may
 * edit the company details) and the legal documents without a published version in a language
 * (core_legal_unpublished - same colours; for the admins who may publish them) and the system
 * status (core_system_status - orange while the newest run has a failed or a warning check, or
 * when the checks stopped running; for the sysadmin role ONLY). Used by
 * CoreNotificationController next to the sources of the applications.
 * @dependencies CoreSecurityEvent, CoreSystemCheck, CompanyTextsMissing, LegalDocumentsMissing,
 *   TranslationController, NotificationContext
 */

namespace App\Services\Notifications;

use App\Http\Controllers\Api\TranslationController;
use App\Models\Core\CoreSecurityEvent;
use App\Models\Core\CoreSystemCheck;
use App\Support\I18n\CompanyTextsMissing;
use App\Support\Legal\LegalDocumentsMissing;

final class CoreNotificationSource implements NotificationSource
{
    /** @description See NotificationSource::kinds(). */
    public function kinds(NotificationContext $context): array
    {
        $kinds = [];
        if ($context->can('core-security-view')) {
            // Informative events need no triage - they do not raise the number (2026-11-29, SE-05).
            $kinds[] = $context->created('core_security_events', '/admin/core/security-events', CoreSecurityEvent::query()->where('severity', '!=', CoreSecurityEvent::NO_TRIAGE_SEVERITY), 'first_seen_at');
        }
        if ($context->can('core-legal-documents-update')) {
            // legal documents without a published version in a switched-on language (grey: the
            // languages being prepared)
            $missing = LegalDocumentsMissing::byLanguage();
            $kinds[] = $context->attention('core_legal_unpublished', '/admin/core/edit-legal', array_sum($missing), $missing,
                LegalDocumentsMissing::byLanguage(TranslationController::inactiveLanguageCodesOfAll()));
        }
        if ($context->can('core-legal-config-update')) {
            $missing = CompanyTextsMissing::byLanguage();
            $kinds[] = $context->attention('core_company_texts_missing', '/admin/core/settings', array_sum($missing), $missing,
                CompanyTextsMissing::byLanguage(TranslationController::inactiveLanguageCodesOfAll()));
        }

        if ($context->isSysadmin()) {
            $kinds[] = $context->attention('core_system_status', '/admin/core/system-status', self::systemStatusCount());
        }

        return $kinds;
    }

    /**
     * @description Checks needing attention in the newest run of the system checks (failed +
     *   warnings); at least 1 when the newest run is older than `stale_after_minutes` (the checks
     *   stopped - the scheduler is down); 0 before the first run.
     * @return int
     */
    private static function systemStatusCount(): int
    {
        $latest = CoreSystemCheck::query()->orderByDesc('id')->first();
        if ($latest === null) {
            return 0;
        }
        $stale = $latest->created_at === null
            || $latest->created_at->lt(now()->subMinutes((int) config('system_status.stale_after_minutes')));

        return $stale ? max(1, $latest->problemCount()) : $latest->problemCount();
    }
}
