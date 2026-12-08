<?php
/**
 * @file ProjectPortalApp.php
 * @path app/Apps/ProjectPortal/ProjectPortalApp.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manifest of the customer project portal (sales leads, orders with their public
 *   order form, projects, checkpoints, threads, updates, approvals, templates, client accounts and
 *   the public portal of a project) - everything the core needs to know about it. Registered in
 *   config/apps.php. A project may come from an order (`order_id`) or a lead (`lead_id`).
 * @dependencies AppManifest; ProjectPortalBaseDataSeeder, ProjectPortalRetentionSource,
 *   ProjectPortalAgendaSource, ProjectPortalLog, CheckProjectSession and the portal models with
 *   attachments; I18nText (texts of a deleted language).
 * @note Languages: the portal has no public texts module of its own - its order e-mail texts are
 *   stored in the central languages of the core (languageModule() CORE_LANGUAGES), so a language
 *   deleted from the catalog removes them too (languageDeleted()); it never depends on the web.
 */

namespace App\Apps\ProjectPortal;

use App\Apps\ProjectPortal\Console\DemoProjectPortalDataCommand;
use App\Apps\ProjectPortal\Database\Seeders\ProjectPortalBaseDataSeeder;
use App\Apps\ProjectPortal\Http\Middleware\CheckProjectPortalActive;
use App\Apps\ProjectPortal\Http\Middleware\CheckProjectSession;
use App\Apps\ProjectPortal\Models\ProjectApproval;
use App\Apps\ProjectPortal\Models\ProjectPortalLog;
use App\Apps\ProjectPortal\Models\ProjectThreadMessage;
use App\Apps\ProjectPortal\Models\ProjectUpdate;
use App\Apps\ProjectPortal\Models\SalesOrder;
use App\Apps\ProjectPortal\Services\ProjectPortalDashboardSource;
use App\Apps\ProjectPortal\Services\ProjectPortalAgendaSource;
use App\Apps\ProjectPortal\Services\ProjectPortalNotificationSource;
use App\Apps\ProjectPortal\Services\ProjectPortalRetentionSource;
use App\Apps\ProjectPortal\Models\ProjectPortalSetting;
use App\Apps\ProjectPortal\Support\SalesOrderEmailTemplate;
use App\Apps\ProjectPortal\Support\PortalSignals;
use App\Support\I18n\I18nText;
use App\Support\Apps\AppAvailability;
use App\Support\Apps\AppManifest;
use App\Support\Uploads\AttachmentPolicy;
use App\Support\History\HistoryType;
use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Models\ProjectAccount;
use App\Apps\ProjectPortal\Models\ProjectApprovalDecision;
use App\Apps\ProjectPortal\Models\ProjectCheckpoint;
use App\Apps\ProjectPortal\Models\ProjectThread;
use App\Apps\ProjectPortal\Models\SalesLead;

final class ProjectPortalApp extends AppManifest
{
    /** @description Upload profile of the portal (thread messages, updates, approvals). */
    public const UPLOAD_PROJECT_THREAD = 'project_thread';

    /** @description Upload profile of the orders (SalesOrder) - public order form and admin. */
    public const UPLOAD_SALES_ORDER = 'sales_order';

    /**
     * @description Upload profiles of the portal (AppManifest::uploadProfiles()) - also read as
     *   constants by the FormRequests (count limit).
     */
    public const UPLOAD_PROFILES = [
        self::UPLOAD_PROJECT_THREAD => [
            'extensions' => [
                'pdf', 'doc', 'docx', 'odt', 'rtf', 'txt', 'xls', 'xlsx', 'ods', 'csv', 'ppt', 'pptx', 'odp',
                'jpg', 'jpeg', 'png', 'gif', 'webp',
                'zip', 'rar', '7z',
            ],
            'max_files' => 5, 'max_file_kb' => 15360, 'max_total_bytes' => null,
        ],
        self::UPLOAD_SALES_ORDER => [
            'extensions' => AttachmentPolicy::MATERIAL_EXTENSIONS, 'max_files' => 10, 'max_file_kb' => 20480, 'max_total_bytes' => 50 * 1024 * 1024,
        ],
    ];

    /** @description See AppManifest::id(). */
    public function id(): string
    {
        return 'project-portal';
    }

    /** @description See AppManifest::tabPermission(). */
    public function tabPermission(): string
    {
        return 'view-project-portal';
    }

    /** @description See AppManifest::logModel(). */
    public function logModel(): string
    {
        return ProjectPortalLog::class;
    }

    /**
     * @description See AppManifest::middlewareAliases(). `project.session` = a valid portal
     *   session of the project in the URL (HttpOnly cookie); `project-portal.active` = the public
     *   portal is not in maintenance.
     */
    public function middlewareAliases(): array
    {
        return ['project.session' => CheckProjectSession::class, 'project-portal.active' => CheckProjectPortalActive::class];
    }

    /** @description See AppManifest::baseDataSeeders(). */
    public function baseDataSeeders(): array
    {
        return [ProjectPortalBaseDataSeeder::class];
    }

    /**
     * @description See AppManifest::historyModels() - projects (with their checkpoints, client
     *   accounts, approvals, news and threads), sales leads and orders (issue #82).
     * @return array<string, HistoryType>
     */
    public function historyModels(): array
    {
        return [
            'project_portal_project'           => HistoryType::record(Project::class, 'project-portal-projects-view'),
            'project_portal_checkpoint'        => HistoryType::part(ProjectCheckpoint::class),
            'project_portal_account'           => HistoryType::part(ProjectAccount::class),
            'project_portal_approval'          => HistoryType::part(ProjectApproval::class),
            'project_portal_approval_decision' => HistoryType::part(ProjectApprovalDecision::class),
            'project_portal_update'            => HistoryType::part(ProjectUpdate::class),
            'project_portal_thread'            => HistoryType::part(ProjectThread::class),
            'project_portal_sales_lead'        => HistoryType::record(SalesLead::class, 'project-portal-sales-leads-view'),
            'project_portal_sales_order'       => HistoryType::record(SalesOrder::class, 'project-portal-sales-orders-view'),
        ];
    }

    /** @description See AppManifest::retentionSources(). */
    public function retentionSources(): array
    {
        return [ProjectPortalRetentionSource::class];
    }

    /** @description See AppManifest::agendaSources(). */
    public function agendaSources(): array
    {
        return [ProjectPortalAgendaSource::class];
    }

    /** @description See AppManifest::commands() - the demo data for a visual check (local installation only). */
    public function commands(): array
    {
        return [DemoProjectPortalDataCommand::class];
    }

    /** @description See AppManifest::dashboardSources() - the metrics and the attention of the dashboard. */
    public function dashboardSources(): array
    {
        return [ProjectPortalDashboardSource::class];
    }

    /** @description See AppManifest::dashboardPermission(). */
    public function dashboardPermission(): ?string
    {
        return 'project-portal-view-dashboard';
    }

    /** @description See AppManifest::notificationSources(). */
    public function notificationSources(): array
    {
        return [ProjectPortalNotificationSource::class];
    }

    /**
     * @description See AppManifest::notificationModels() - new / changed records of the kinds of
     *   the menu (instant updates).
     */
    public function notificationModels(): array
    {
        return [SalesOrder::class, SalesLead::class];
    }

    /** @description See AppManifest::realtimeSignals() - the conversations of the portal (PortalSignals). */
    public function realtimeSignals(): array
    {
        return PortalSignals::TYPES;
    }

    /** @description See AppManifest::realtimePrefix() - `portal.*` (shorter than project_portal). */
    public function realtimePrefix(): string
    {
        return 'portal';
    }

    /** @description See AppManifest::availabilityModels() - the maintenance switch of the application. */
    public function availabilityModels(): array
    {
        return [ProjectPortalSetting::class];
    }

    /** @description See AppManifest::uploadProfiles(). */
    public function uploadProfiles(): array
    {
        return self::UPLOAD_PROFILES;
    }

    /** @description See AppManifest::uploadFolders() - the ATTACHMENT_FOLDER of the controllers. */
    public function uploadFolders(): array
    {
        return [
            'web/project_threads',
            'web/project_updates',
            'web/project_approvals',
            'web/sales_orders',
        ];
    }

    /** @description See AppManifest::morphMap(). */
    public function morphMap(): array
    {
        return [
            'project_thread_message' => ProjectThreadMessage::class,
            'project_update'         => ProjectUpdate::class,
            'project_approval'       => ProjectApproval::class,
            'sales_order'            => SalesOrder::class,
        ];
    }

    /** @description See AppManifest::availability() - the switch of the public portal and order form (project-portal/maintenance). */
    public function availability(): AppAvailability
    {
        $settings = ProjectPortalSetting::query()->first();

        return new AppAvailability((bool) ($settings->is_portal_active ?? true), $settings?->portal_maintenance_message);
    }

    /** @description See AppManifest::languageModule() - the order e-mail texts use the central languages. */
    public function languageModule(): string
    {
        return self::CORE_LANGUAGES;
    }

    /**
     * @description See AppManifest::contentMissing() - the empty texts of the order confirmation
     *   e-mail in a central language (`portal_order_email` - the client would get Czech there).
     */
    public function contentMissing(string $code): array
    {
        $count = count(SalesOrderEmailTemplate::missingIn(ProjectPortalSetting::query()->first() ?? new \stdClass(), strtolower($code)));

        return $count > 0 ? ['portal_order_email' => $count] : [];
    }

    /** @description See AppManifest::languageDeleted() - the texts of the order confirmation e-mail. */
    public function languageDeleted(string $code): void
    {
        $settings = ProjectPortalSetting::query()->first();
        if ($settings) {
            I18nText::forget($settings, ['sales_order_email_subject_i18n', 'sales_order_email_title_i18n',
                'sales_order_email_intro_i18n', 'sales_order_email_outro_i18n', 'sales_order_email_labels_i18n'], $code);
        }
    }

    /**
     * @description See AppManifest::sensitivePermissions() - logs (IP addresses) and records with
     *   personal data of visitors / customers.
     * @return array<int, string>
     */
    public function sensitivePermissions(): array
    {
        return ['project-portal-view-logs', 'project-portal-sales-leads-view', 'project-portal-sales-orders-view'];
    }
}
