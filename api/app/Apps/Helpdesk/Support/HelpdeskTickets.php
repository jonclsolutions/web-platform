<?php
/**
 * @file HelpdeskTickets.php
 * @path app/Apps/Helpdesk/Support/HelpdeskTickets.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Writing into a report and deleting it - the same for the client, the team and the
 *   retention: a message with its attachments, the e-mail to the reporter, the deletion with the files.
 * @dependencies HelpdeskTicket, HelpdeskMessage, HelpdeskTicketMail, HandlesAttachments.
 */

namespace App\Apps\Helpdesk\Support;

use App\Apps\Helpdesk\Mail\HelpdeskTicketMail;
use App\Apps\Helpdesk\Models\HelpdeskMessage;
use App\Apps\Helpdesk\Models\HelpdeskTicket;
use App\Traits\HandlesAttachments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

final class HelpdeskTickets
{
    use HandlesAttachments;

    /**
     * @description Adds a message and saves the report (its state set before by the caller).
     * @param Request $request Attachments of the request.
     * @param HelpdeskTicket $ticket The report.
     * @param array{author: string, author_name: string, body: string, is_internal?: bool} $values
     * @return HelpdeskMessage
     */
    public function write(Request $request, HelpdeskTicket $ticket, array $values): HelpdeskMessage
    {
        $message = DB::transaction(function () use ($ticket, $values) {
            // also without a change of the state: the last activity of the list
            $ticket->forceFill(['updated_at' => now()])->save();

            return $ticket->messages()->create($values);
        });
        $this->storeAttachments($request, $message, HelpdeskTicket::ATTACHMENT_FOLDER);

        return $message;
    }

    /**
     * @description E-mail to the reporter; a failure is reported, it never undoes what was saved.
     * @param HelpdeskTicket $ticket The report.
     * @param string $kind HelpdeskTicketMail::RECEIVED | REPLY | RESOLVED.
     * @param string $reply Text of the reply ('' = none).
     * @return void
     */
    public function tellReporter(HelpdeskTicket $ticket, string $kind, string $reply = ''): void
    {
        try {
            Mail::to($ticket->reporter_email)->queue(new HelpdeskTicketMail($ticket, $kind, $reply));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @description Deletes a report with its messages and files.
     * @param HelpdeskTicket $ticket The report.
     * @return void
     */
    public function delete(HelpdeskTicket $ticket): void
    {
        foreach ($ticket->messages()->with('attachments')->get() as $message) {
            $this->deleteAllAttachments($message);
        }
        $this->deleteAllAttachments($ticket);
        $ticket->delete();
    }
}
