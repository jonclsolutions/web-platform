<?php
/**
 * @file ProjectPortalLog.php
 * @path app/Apps/ProjectPortal/Models/ProjectPortalLog.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Audit log of the project portal (project_portal_logs): changes of projects, their
 *   checkpoints, threads, updates, approvals, templates and client accounts made in the admin, and
 *   the activity of the clients in the portal (sign-in, threads, decisions); its own event types
 *   of the changes of data (changeEvents).
 * @dependencies AuditLog (columns, casts, author).
 */

namespace App\Apps\ProjectPortal\Models;

use App\Models\Core\AuditLog;

final class ProjectPortalLog extends AuditLog
{
    /** @var string Table of the log. */
    protected $table = 'project_portal_logs';

    /**
     * @description Changes of data of the portal with their own event types: bulk deletes, the
     *   templates, threads, checkpoints, approvals, updates of a project and the client accounts,
     *   and the decisions of the clients (not the sign-ins, the links, the tokens, the passwords or
     *   the preferences of the e-mails).
     */
    public const PORTAL_CHANGE_EVENTS = [
        'soft_delete_bulk', 'hard_delete_bulk',
        'template_create', 'template_update', 'template_delete', 'template_apply',
        'thread_create', 'thread_assign', 'thread_close', 'thread_reopen',
        'checkpoint_status', 'checkpoint_order',
        'approval_create', 'approval_update', 'approval_delete', 'approval_reopen', 'approval_cancel',
        'update_create', 'update_update', 'update_delete',
        'account_create', 'account_update', 'account_delete',
        'portal_thread_create', 'portal_thread_status', 'portal_approval_decision',
    ];

    /**
     * @description The shared changes and those of the portal.
     * @return array<int, string>
     */
    public static function changeEvents(): array
    {
        return [...parent::CHANGE_EVENTS, ...self::PORTAL_CHANGE_EVENTS];
    }
}
