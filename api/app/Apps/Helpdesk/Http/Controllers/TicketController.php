<?php
/**
 * @file TicketController.php
 * @path app/Apps/Helpdesk/Http/Controllers/TicketController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reports of the clients in the administration (helpdesk/tickets): the list, one report,
 *   its state and priority, an answer or an internal note, deletion; the own choice of the e-mails.
 * @note The reporter gets an e-mail about an answer and about the solution, never about a note, the
 *   priority or another state.
 * @security The log rows carry the number only - no text, name nor address.
 * @dependencies HelpdeskTicket, HelpdeskTickets, HelpdeskRecipients, TicketResource, ListFilter.
 */

namespace App\Apps\Helpdesk\Http\Controllers;

use App\Apps\Helpdesk\HelpdeskApp;
use App\Apps\Helpdesk\Http\Requests\SubmitTicketRequest;
use App\Apps\Helpdesk\Http\Resources\TicketResource;
use App\Apps\Helpdesk\Mail\HelpdeskTicketMail;
use App\Apps\Helpdesk\Models\HelpdeskLog;
use App\Apps\Helpdesk\Models\HelpdeskMessage;
use App\Apps\Helpdesk\Models\HelpdeskTicket;
use App\Apps\Helpdesk\Support\HelpdeskRecipients;
use App\Apps\Helpdesk\Support\HelpdeskTickets;
use App\Http\Controllers\Controller;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Http\PerPage;
use App\Support\Uploads\AttachmentPolicy;
use App\Traits\AppliesSafeSorting;
use App\Traits\LogsActivity;
use App\Traits\RequiresPasswordConfirmation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TicketController extends Controller
{
    use AppliesSafeSorting, LogsActivity, RequiresPasswordConfirmation;

    /** @description Views of the list: without the resolved ones / only them (anything else = all). */
    private const VIEW_OPEN = 'open';
    private const VIEW_RESOLVED = 'resolved';

    /**
     * @param HelpdeskTickets $tickets Writing into a report.
     */
    public function __construct(private readonly HelpdeskTickets $tickets)
    {
    }

    /**
     * @description Fields of the filter builder of the list.
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'number' => ListField::text('number'),
            'status' => ListField::choice('status', HelpdeskTicket::STATUSES),
            'type' => ListField::choice('type', HelpdeskTicket::TYPES),
            'impact' => ListField::choice('impact', HelpdeskTicket::IMPACTS),
            'priority' => ListField::choice('priority', HelpdeskTicket::PRIORITIES),
            'reporter_name' => ListField::text('reporter_name'),
            'reporter_email' => ListField::text('reporter_email'),
            'created_at' => ListField::date('created_at'),
        ];
    }

    /**
     * @description The reports with their projects.
     * @param Request $request preset (open | resolved), project_id, search, filter conditions, sorting, paging.
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = HelpdeskTicket::query()->with('project');
        match ($request->input('preset')) {
            self::VIEW_OPEN => $query->where('status', '!=', HelpdeskTicket::STATUS_RESOLVED),
            self::VIEW_RESOLVED => $query->where('status', HelpdeskTicket::STATUS_RESOLVED),
            default => null,
        };
        if (is_numeric($request->input('project_id'))) {
            $query->where('project_id', (int) $request->input('project_id'));
        }
        if ($request->filled('search')) {
            $text = (string) $request->input('search');
            $query->where(function (Builder $group) use ($text) {
                foreach (['number', 'description', 'reporter_name', 'reporter_email'] as $column) {
                    Like::contains($group, $column, $text, 'or');
                }
                $group->orWhereHas('project', function (Builder $project) use ($text) {
                    $project->where(function (Builder $names) use ($text) {
                        Like::contains($names, 'name', $text, 'or');
                        Like::contains($names, 'client', $text, 'or');
                    });
                });
            });
        }
        ListFilter::apply($query, $request, $this->filterFields());
        $this->applySorting($query, $request, 'created_at', 'desc');

        return $this->respondPaginated($query->paginate(PerPage::of($request)), TicketResource::class);
    }

    /**
     * @param int $id
     * @return JsonResponse
     */
    public function show(int $id): JsonResponse
    {
        return $this->detail(HelpdeskTicket::findOrFail($id));
    }

    /**
     * @description The state and the priority. The solution is told to the reporter.
     * @param Request $request { status?, priority? }
     * @param int $id
     * @return JsonResponse
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'required', Rule::in(HelpdeskTicket::STATUSES)],
            'priority' => ['sometimes', 'required', Rule::in(HelpdeskTicket::PRIORITIES)],
        ]);
        $ticket = HelpdeskTicket::findOrFail($id);
        $before = [$ticket->status, $ticket->priority];
        $ticket->moveTo($data['status'] ?? $ticket->status);
        $ticket->priority = $data['priority'] ?? $ticket->priority;
        if ($ticket->isDirty()) {
            $ticket->save();
            $this->log($request, 'ticket_updated', "Report {$ticket->number}: {$before[0]} → {$ticket->status}, {$before[1]} → {$ticket->priority}.", $ticket);
            if ($ticket->status === HelpdeskTicket::STATUS_RESOLVED && $before[0] !== HelpdeskTicket::STATUS_RESOLVED) {
                $this->tickets->tellReporter($ticket, HelpdeskTicketMail::RESOLVED);
            }
        }

        return $this->detail($ticket);
    }

    /**
     * @description An answer to the reporter (e-mail) with an optional new state, or an internal note.
     *   The first answer of a new report takes it over (in progress).
     * @param Request $request { body, is_internal, status?, attachments[] }
     * @param int $id
     * @return JsonResponse 201
     */
    public function reply(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:' . SubmitTicketRequest::DESCRIPTION_MAX],
            'is_internal' => ['required', 'boolean'],
            'status' => ['nullable', Rule::in(HelpdeskTicket::STATUSES)],
            'attachments' => ['nullable', 'array', 'max:' . HelpdeskApp::UPLOAD_PROFILES[HelpdeskApp::UPLOAD_TICKET]['max_files']],
            'attachments.*' => AttachmentPolicy::fileRules(HelpdeskApp::UPLOAD_TICKET),
        ]);
        $ticket = HelpdeskTicket::findOrFail($id);
        $internal = $request->boolean('is_internal');
        if (!$internal) {
            $ticket->moveTo($data['status'] ?? ($ticket->status === HelpdeskTicket::STATUS_NEW ? HelpdeskTicket::STATUS_IN_PROGRESS : $ticket->status));
        }
        $this->tickets->write($request, $ticket, [
            'author' => HelpdeskMessage::AUTHOR_TEAM, 'is_internal' => $internal, 'body' => $data['body'],
            'author_name' => (string) ($request->user()->full_name ?: $request->user()->user_email),
        ]);
        $this->log($request, $internal ? 'ticket_note' : 'ticket_replied', ($internal ? 'Internal note' : 'Answer') . " in the report {$ticket->number}.", $ticket);
        if (!$internal) {
            $this->tickets->tellReporter($ticket, $ticket->status === HelpdeskTicket::STATUS_RESOLVED ? HelpdeskTicketMail::RESOLVED : HelpdeskTicketMail::REPLY, $data['body']);
        }

        return $this->detail($ticket, 201);
    }

    /**
     * @description Deletes a report with its messages and files (confirmed by the own password).
     * @param Request $request
     * @param int $id
     * @return JsonResponse 204; 403 PASSWORD_CONFIRMATION_REQUIRED
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $ticket = HelpdeskTicket::findOrFail($id);
        if ($refused = $this->requirePasswordConfirmation($request, "helpdesk-ticket:{$ticket->id}")) {
            return $refused;
        }
        $this->tickets->delete($ticket);
        $this->log($request, 'ticket_deleted', "Report {$ticket->number} was deleted.", $ticket);

        return response()->json(null, 204);
    }

    /**
     * @description The own choice of the e-mails and whether they come to the account now.
     * @param Request $request
     * @return JsonResponse { email, delivered }
     */
    public function myMail(Request $request): JsonResponse
    {
        $id = (int) $request->user()->id;
        $on = HelpdeskRecipients::isOn($id);

        return $this->respond(['email' => $on, 'delivered' => $on && HelpdeskRecipients::recipients()->contains('id', $id)]);
    }

    /**
     * @description Switches the e-mails of the signed-in account on / off.
     * @param Request $request { email: bool }
     * @return JsonResponse The same as myMail().
     */
    public function setMyMail(Request $request): JsonResponse
    {
        $on = (bool) $request->validate(['email' => 'required|boolean'])['email'];
        if (HelpdeskRecipients::set((int) $request->user()->id, $on)) {
            $this->logAction($request, HelpdeskLog::class, $on ? 'mail_on' : 'mail_off', 'HelpdeskTicket',
                'E-mails of the reports switched ' . ($on ? 'on' : 'off'), (int) $request->user()->id, 'User');
        }

        return $this->myMail($request);
    }

    /**
     * @description The whole report.
     * @param HelpdeskTicket $ticket
     * @param int $status HTTP status.
     * @return JsonResponse
     */
    private function detail(HelpdeskTicket $ticket, int $status = 200): JsonResponse
    {
        return $this->respond(new TicketResource($ticket->load(['project', 'attachments', 'messages.attachments'])), $status);
    }

    /**
     * @description One row of the log (without the text).
     * @param Request $request
     * @param string $event
     * @param string $description
     * @param HelpdeskTicket $ticket
     * @return void
     */
    private function log(Request $request, string $event, string $description, HelpdeskTicket $ticket): void
    {
        $this->logAction($request, HelpdeskLog::class, $event, 'HelpdeskTicket', $description, $ticket->id, 'HelpdeskTicket', ['body', 'attachments']);
    }
}
