<?php
/**
 * @file HelpdeskApp.php
 * @path app/Apps/Helpdesk/HelpdeskApp.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manifest of the application "Helpdesk" - the reports of the clients (errors,
 *   questions, ideas) about their projects: who may report, how the project is recognised and what
 *   the team does with it. Registered in config/apps.php.
 * @note Switched on only on the central installation (`HELPDESK_ENABLED=true`, config/apps.php
 *   `enabled`) - the clients never have it, elsewhere it does not exist (no routes, tab, jobs).
 * @note Independent of JS Servery: a project needs no monitored server.
 * @dependencies AppManifest; HelpdeskBaseDataSeeder, HelpdeskLog, HelpdeskProject,
 *   HelpdeskRetentionSource; config.php (`config('helpdesk.…')`).
 */

namespace App\Apps\Helpdesk;

use App\Apps\Helpdesk\Console\DemoHelpdeskDataCommand;
use App\Apps\Helpdesk\Database\Seeders\HelpdeskBaseDataSeeder;
use App\Apps\Helpdesk\Http\Middleware\CheckHelpdeskSession;
use App\Apps\Helpdesk\Models\HelpdeskLog;
use App\Apps\Helpdesk\Models\HelpdeskMessage;
use App\Apps\Helpdesk\Models\HelpdeskProject;
use App\Apps\Helpdesk\Models\HelpdeskTicket;
use App\Apps\Helpdesk\Services\HelpdeskRetentionSource;
use App\Support\Apps\AppAvailability;
use App\Support\Apps\AppManifest;
use App\Support\History\HistoryType;

final class HelpdeskApp extends AppManifest
{
    /** @description Upload profile of the attachments of a report. */
    public const UPLOAD_TICKET = 'helpdesk_ticket';

    /** @description See AppManifest::uploadProfiles(). */
    public const UPLOAD_PROFILES = [
        self::UPLOAD_TICKET => ['extensions' => ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf'], 'max_files' => 5, 'max_file_kb' => 10240, 'max_total_bytes' => null],
    ];

    /** @description See AppManifest::id(). */
    public function id(): string
    {
        return 'helpdesk';
    }

    /** @description See AppManifest::tabPermission(). */
    public function tabPermission(): string
    {
        return 'view-helpdesk';
    }

    /** @description See AppManifest::logModel(). */
    public function logModel(): string
    {
        return HelpdeskLog::class;
    }

    /** @description See AppManifest::baseDataSeeders(). */
    public function baseDataSeeders(): array
    {
        return [HelpdeskBaseDataSeeder::class];
    }

    /** @description See AppManifest::middlewareAliases() - `helpdesk.session` = an entry to the public page. */
    public function middlewareAliases(): array
    {
        return ['helpdesk.session' => CheckHelpdeskSession::class];
    }

    /** @description See AppManifest::uploadProfiles(). */
    public function uploadProfiles(): array
    {
        return self::UPLOAD_PROFILES;
    }

    /** @description See AppManifest::uploadFolders(). */
    public function uploadFolders(): array
    {
        return [HelpdeskTicket::ATTACHMENT_FOLDER];
    }

    /** @description See AppManifest::morphMap(). */
    public function morphMap(): array
    {
        return ['helpdesk_ticket' => HelpdeskTicket::class, 'helpdesk_message' => HelpdeskMessage::class];
    }

    /**
     * @description See AppManifest::availability(): the page /helpdesk is always online - it has no
     *   maintenance switch, clients report problems here also while everything else is off.
     */
    public function availability(): AppAvailability
    {
        return new AppAvailability(true);
    }

    /** @description See AppManifest::supportLinks(). */
    public function supportLinks(): array
    {
        return [['path' => '/helpdesk', 'label_i18n' => ['cz' => 'Nahlásit chybu', 'en' => 'Report a problem']]];
    }

    /** @description See AppManifest::commands(). */
    public function commands(): array
    {
        return [DemoHelpdeskDataCommand::class];
    }

    /** @description See AppManifest::robotsDisallowed() - the page is for the clients, not for search engines. */
    public function robotsDisallowed(): array
    {
        return ['/*/helpdesk'];
    }

    /** @description See AppManifest::retentionSources() - the resolved reports and the audit log (GDPR storage limitation). */
    public function retentionSources(): array
    {
        return [HelpdeskRetentionSource::class];
    }

    /**
     * @description See AppManifest::historyModels() - the projects (the code and the key only as "changed").
     * @return array<string, HistoryType>
     */
    public function historyModels(): array
    {
        return ['helpdesk_project' => HistoryType::record(HelpdeskProject::class, 'helpdesk-projects-view')];
    }

    /**
     * @description See AppManifest::sensitivePermissions() - the log (IP addresses), the reports
     *   and the projects (people of the clients, support codes, keys).
     * @return array<int, string>
     */
    public function sensitivePermissions(): array
    {
        return ['helpdesk-view-logs', 'helpdesk-tickets-view', 'helpdesk-tickets-manage', 'helpdesk-projects-view', 'helpdesk-projects-manage'];
    }
}
