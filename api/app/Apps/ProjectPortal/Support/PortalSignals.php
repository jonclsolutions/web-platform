<?php
/**
 * @file PortalSignals.php
 * @path app/Apps/ProjectPortal/Support/PortalSignals.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Signals of the conversations of the project portal (backlog B-02, zadání 4.1 /
 *   4.2), sent from the models (ProjectThread, ProjectThreadMessage) - whoever writes a message or
 *   changes a thread (client, admin, an automation), both sides learn it at once:
 *   - portal.thread.message {project, thread, message}: a new message - the admins of the
 *     projects page; the client sessions of the project ONLY for a public message (an internal
 *     note never reaches a client, not even as a signal);
 *   - portal.thread.created {project, thread}: a new thread - both sides;
 *   - portal.thread.updated {project, thread}: status, subject or priority (both sides), the
 *     assignee (admins only - "Moje");
 *   - portal.thread.read {project, thread}: read by the client ("přečteno klientem" for the
 *     admins, the unread badges of the other client tabs) or by an admin (the other admins);
 *   - portal.session.ended {}: the client sessions are about to end (account removed, password
 *     reset, the project closed) - the open portal goes to the login at once.
 * @note Only ids travel; both sides load the data through their API (permissions, session).
 * @dependencies Realtime, AdminAudience, PortalAudience, ProjectThread, ProjectThreadMessage
 */

namespace App\Apps\ProjectPortal\Support;

use App\Apps\ProjectPortal\Models\ProjectThread;
use App\Apps\ProjectPortal\Models\ProjectThreadMessage;
use App\Support\Realtime\AdminAudience;
use App\Support\Realtime\Realtime;

final class PortalSignals
{
    /** @description Types of the application (ProjectPortalApp::realtimeSignals()). */
    public const TYPES = [
        'portal.thread.message',
        'portal.thread.created',
        'portal.thread.updated',
        'portal.thread.read',
        'portal.session.ended',
    ];

    /** @description Changes of a thread the client sees. */
    private const PUBLIC_CHANGES = ['status', 'subject', 'priority'];

    /** @description Admins who see the conversations of the projects. */
    public static function admins(): AdminAudience
    {
        return AdminAudience::permission('project-portal-projects-view', 'project-portal');
    }

    /**
     * @description A message was written.
     * @param ProjectThreadMessage $message The new message.
     * @return void
     */
    public static function messageCreated(ProjectThreadMessage $message): void
    {
        $thread = $message->thread;
        if ($thread === null) {
            return;
        }
        $ids = ['project' => (int) $thread->project_id, 'thread' => (int) $thread->id, 'message' => (int) $message->id];
        Realtime::signal('portal.thread.message', $ids, self::admins());
        if (!$message->is_internal) {
            Realtime::signal('portal.thread.message', $ids, PortalAudience::project((int) $thread->project_id));
        }
    }

    /**
     * @description A thread was opened.
     * @param ProjectThread $thread The new thread.
     * @return void
     */
    public static function threadCreated(ProjectThread $thread): void
    {
        $ids = ['project' => (int) $thread->project_id, 'thread' => (int) $thread->id];
        Realtime::signal('portal.thread.created', $ids, self::admins());
        Realtime::signal('portal.thread.created', $ids, PortalAudience::project((int) $thread->project_id));
    }

    /**
     * @description A thread was saved: its state, its assignee or a read mark changed.
     * @param ProjectThread $thread The saved thread (with its changes).
     * @return void
     */
    public static function threadUpdated(ProjectThread $thread): void
    {
        $ids = ['project' => (int) $thread->project_id, 'thread' => (int) $thread->id];
        $public = $thread->wasChanged(self::PUBLIC_CHANGES);
        if ($public || $thread->wasChanged('assignee_id')) {
            Realtime::signal('portal.thread.updated', $ids, self::admins());
        }
        if ($public) {
            Realtime::signal('portal.thread.updated', $ids, PortalAudience::project((int) $thread->project_id));
        }
        if ($thread->wasChanged('customer_last_read_at')) {
            Realtime::signal('portal.thread.read', $ids, self::admins());
            Realtime::signal('portal.thread.read', $ids, PortalAudience::project((int) $thread->project_id));
        }
        if ($thread->wasChanged('admin_last_read_at')) {
            Realtime::signal('portal.thread.read', $ids, self::admins());
        }
    }

    /**
     * @description The client sessions of a project / an account are about to end - call it
     *   BEFORE they are deleted (the channels are taken from the live sessions).
     * @param PortalAudience $sessions The ending sessions.
     * @return void
     */
    public static function sessionsEnding(PortalAudience $sessions): void
    {
        Realtime::signal('portal.session.ended', [], $sessions);
    }
}
