<?php
/**
 * @file HelpdeskPublicController.php
 * @path app/Apps/Helpdesk/Http/Controllers/HelpdeskPublicController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The public page /helpdesk: the entry (support code, or a link sent to the e-mail of a
 *   contact), who is in and what he may report about, a new report with its attachments, the reports
 *   the entry may see and the answers in them.
 * @security The answer to a request for a link is always the same - it does not tell whether the
 *   address is known. A wrong code and the code of a closed project look the same. No IP address
 *   is stored with a report.
 * @dependencies HelpdeskSession, HelpdeskTicket, HelpdeskCookie, HelpdeskLinkMail, HandlesAttachments;
 *   middleware `public.form` (captcha), `helpdesk.session`.
 */

namespace App\Apps\Helpdesk\Http\Controllers;

use App\Apps\Helpdesk\HelpdeskApp;
use App\Apps\Helpdesk\Http\Requests\SaveProjectRequest;
use App\Apps\Helpdesk\Http\Requests\SubmitTicketRequest;
use App\Apps\Helpdesk\Http\Resources\PublicTicketResource;
use App\Apps\Helpdesk\Mail\HelpdeskLinkMail;
use App\Apps\Helpdesk\Mail\HelpdeskTicketMail;
use App\Apps\Helpdesk\Models\HelpdeskContact;
use App\Apps\Helpdesk\Models\HelpdeskMessage;
use App\Apps\Helpdesk\Models\HelpdeskProject;
use App\Apps\Helpdesk\Models\HelpdeskSession;
use App\Apps\Helpdesk\Models\HelpdeskTicket;
use App\Apps\Helpdesk\Support\HelpdeskCookie;
use App\Apps\Helpdesk\Support\HelpdeskRecipients;
use App\Apps\Helpdesk\Support\HelpdeskTickets;
use App\Http\Controllers\Controller;
use App\Support\Legal\LegalDocuments;
use App\Support\Uploads\AttachmentPolicy;
use App\Traits\HandlesAttachments;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class HelpdeskPublicController extends Controller
{
    use HandlesAttachments;

    /**
     * @param HelpdeskTickets $tickets Writing into a report.
     */
    public function __construct(private readonly HelpdeskTickets $tickets)
    {
    }

    /** @description Languages of the page and of its e-mails, the first is the default. */
    private const LANGUAGES = ['cz', 'en'];

    /** @description Most reports of the list of a client. */
    private const LIST_MAX = 200;

    /** @description Attempts to give a report a free number. */
    private const NUMBER_ATTEMPTS = 5;

    /**
     * @description The Helpdesk runs on this installation (elsewhere 404 - the page does not exist).
     * @return JsonResponse
     */
    public function status(): JsonResponse
    {
        return $this->respond(['is_active' => true]);
    }

    /**
     * @description Entry with the support code of an open project.
     * @param Request $request { code, email, lang }
     * @return JsonResponse Who is in + the cookie; 422 CODE_UNKNOWN.
     */
    public function enterCode(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:40', 'email' => self::emailRules()]);
        $project = HelpdeskProject::ofSupportCode($data['code']);
        if ($project === null) {
            return response()->json(['message' => 'The support code is not valid.', 'error_code' => 'CODE_UNKNOWN'], 422);
        }
        [$session, $token] = HelpdeskSession::ofCode($project, mb_strtolower($data['email']), $this->lang($request));

        return $this->entered($request, $session, $session->projects(), $token);
    }

    /**
     * @description Sends a one-time link to a contact of an open project.
     * @param Request $request { email, lang }
     * @return JsonResponse 202, also for an unknown address.
     */
    public function requestLink(Request $request): JsonResponse
    {
        $email = mb_strtolower($request->validate(['email' => self::emailRules()])['email']);
        $known = HelpdeskContact::query()->where('email', $email)
            ->whereHas('project', fn ($project) => $project->where('is_closed', false))->exists();
        if ($known) {
            $lang = $this->lang($request);
            // a failure must not tell that the address is known
            try {
                Mail::to($email)->queue(new HelpdeskLinkMail(HelpdeskSession::newLink($email, $lang), $lang));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json(['message' => 'If the address is known, a link was sent to it.'], 202);
    }

    /**
     * @description Opens the link of an e-mail: the one to enter (once), or the one of a report.
     *   Whoever is in and sees the report already stays in as he is.
     * @param Request $request { token }
     * @return JsonResponse Who is in + the cookie; 422 LINK_INVALID (used, expired, unknown).
     */
    public function openLink(Request $request): JsonResponse
    {
        $token = $request->validate(['token' => 'required|string|max:100'])['token'];
        $ticket = HelpdeskTicket::ofLink($token);
        if ($ticket !== null) {
            $cookie = $request->cookie(HelpdeskCookie::NAME);
            $current = is_string($cookie) ? HelpdeskSession::ofToken($cookie) : null;
            if ($current !== null && $current->isAlive() && $current->tickets()->whereKey($ticket->id)->exists()) {
                return $this->respond($this->describe($current, $current->projects(), $ticket));
            }
            [$session, $sessionToken] = HelpdeskSession::ofTicket($ticket);

            return $this->entered($request, $session, $session->projects(), $sessionToken, $ticket);
        }
        $opened = HelpdeskSession::openLink($token);
        $projects = $opened === null ? null : $opened[0]->projects();
        if ($projects === null || $projects->isEmpty()) {
            return response()->json(['message' => 'The link is not valid any more.', 'error_code' => 'LINK_INVALID'], 422);
        }

        return $this->entered($request, $opened[0], $projects, $opened[1]);
    }

    /**
     * @description Who is in and what he may report about.
     * @param Request $request
     * @return JsonResponse
     */
    public function session(Request $request): JsonResponse
    {
        return $this->respond($this->describe($request->attributes->get('helpdesk_session'), $request->attributes->get('helpdesk_projects')));
    }

    /**
     * @description Ends the entry.
     * @param Request $request
     * @return JsonResponse 204
     */
    public function leave(Request $request): JsonResponse
    {
        $request->attributes->get('helpdesk_session')->delete();

        return response()->json(null, 204)->withCookie(HelpdeskCookie::forget($request));
    }

    /**
     * @description A new report. A contact may leave the project out (a general question); with the
     *   support code it is always the project of the code.
     * @param SubmitTicketRequest $request
     * @return JsonResponse 201 { number }
     * @throws ValidationException For a project the entry may not report about.
     */
    public function store(SubmitTicketRequest $request): JsonResponse
    {
        /** @var HelpdeskSession $session */
        $session = $request->attributes->get('helpdesk_session');
        // the link of one report shows only that report
        abort_if($session->source === HelpdeskSession::SOURCE_TICKET, 403);
        $data = $request->validated();
        $lang = $this->lang($request);
        $values = [
            'project_id' => $this->projectOf($session, $request->attributes->get('helpdesk_projects'), $data['project'] ?? null)?->id,
            'source' => $session->source,
            'is_verified' => $session->isVerified(),
            'type' => $data['type'],
            'impact' => in_array($data['type'], HelpdeskTicket::TYPES_WITH_IMPACT, true) ? $data['impact'] : null,
            'status' => HelpdeskTicket::STATUS_NEW,
            'description' => $data['description'],
            'reporter_name' => $data['name'],
            'reporter_email' => $session->email,
            'place' => $data['place'] ?? null,
            'happened' => $data['happened'] ?? null,
            'version' => $data['version'] ?? null,
            'browser' => Str::limit((string) $request->userAgent(), 300, '') ?: null,
            'lang' => $lang,
            'privacy_policy_version_id' => LegalDocuments::versionIdFor('gdpr', $lang),
        ];
        $ticket = $this->createNumbered($values);
        $this->storeAttachments($request, $ticket, HelpdeskTicket::ATTACHMENT_FOLDER);
        $this->tickets->tellReporter($ticket, HelpdeskTicketMail::RECEIVED);
        HelpdeskRecipients::announce($ticket, false);

        return $this->respond(['number' => $ticket->number], 201);
    }

    /**
     * @description The reports the entry may see, the last changed first (at most LIST_MAX).
     * @param Request $request
     * @return JsonResponse
     */
    public function tickets(Request $request): JsonResponse
    {
        return $this->respond(PublicTicketResource::collection($request->attributes->get('helpdesk_session')->tickets()
            ->with('project')->latest('updated_at')->latest('id')->limit(self::LIST_MAX)->get()));
    }

    /**
     * @description One report with its answers.
     * @param Request $request
     * @param string $number
     * @return JsonResponse 404 also for a report of somebody else.
     */
    public function ticket(Request $request, string $number): JsonResponse
    {
        return $this->ticketDetail($this->ticketOf($request, $number));
    }

    /**
     * @description An answer of the client; a waiting or resolved report goes back to work.
     * @param Request $request { body, attachments[] }
     * @param string $number
     * @return JsonResponse 201 The report; 409 PROJECT_CLOSED.
     */
    public function answer(Request $request, string $number): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:' . SubmitTicketRequest::DESCRIPTION_MAX],
            'attachments' => ['nullable', 'array', 'max:' . HelpdeskApp::UPLOAD_PROFILES[HelpdeskApp::UPLOAD_TICKET]['max_files']],
            'attachments.*' => AttachmentPolicy::fileRules(HelpdeskApp::UPLOAD_TICKET),
        ]);
        $ticket = $this->ticketOf($request, $number);
        if (!$ticket->takesAnswers()) {
            return response()->json(['message' => 'The project is closed.', 'error_code' => 'PROJECT_CLOSED'], 409);
        }
        /** @var HelpdeskSession $session */
        $session = $request->attributes->get('helpdesk_session');
        if (in_array($ticket->status, [HelpdeskTicket::STATUS_WAITING, HelpdeskTicket::STATUS_RESOLVED], true)) {
            $ticket->moveTo(HelpdeskTicket::STATUS_IN_PROGRESS);
        }
        $this->tickets->write($request, $ticket, [
            'author' => HelpdeskMessage::AUTHOR_CLIENT, 'body' => $data['body'],
            'author_name' => $session->email === $ticket->reporter_email ? $ticket->reporter_name : ($this->contactName($session, $request->attributes->get('helpdesk_projects')) ?: $session->email),
        ]);
        HelpdeskRecipients::announce($ticket, true);

        return $this->ticketDetail($ticket, 201);
    }

    /**
     * @description A report the entry may see.
     * @param Request $request
     * @param string $number
     * @return HelpdeskTicket
     */
    private function ticketOf(Request $request, string $number): HelpdeskTicket
    {
        return $request->attributes->get('helpdesk_session')->tickets()->where('number', $number)->firstOrFail();
    }

    /**
     * @param HelpdeskTicket $ticket
     * @param int $status HTTP status.
     * @return JsonResponse The whole report.
     */
    private function ticketDetail(HelpdeskTicket $ticket, int $status = 200): JsonResponse
    {
        return $this->respond(new PublicTicketResource($ticket->load(['project', 'attachments', 'messages.attachments'])), $status);
    }

    /**
     * @description Stores a report under the next free number.
     * @param array<string, mixed> $values
     * @return HelpdeskTicket
     */
    private function createNumbered(array $values): HelpdeskTicket
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn () => HelpdeskTicket::create(['number' => HelpdeskTicket::nextNumber()] + $values));
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::NUMBER_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * @description The project of a report.
     * @param HelpdeskSession $session The entry.
     * @param Collection<int, HelpdeskProject> $projects Projects of the entry.
     * @param string|null $publicId What the form sent.
     * @return HelpdeskProject|null null = a general question.
     * @throws ValidationException For another project.
     */
    private function projectOf(HelpdeskSession $session, Collection $projects, ?string $publicId): ?HelpdeskProject
    {
        if ($session->source !== HelpdeskSession::SOURCE_EMAIL) {
            return $projects->first();
        }
        if ($publicId === null || $publicId === '') {
            return null;
        }

        return $projects->firstWhere('public_id', $publicId)
            ?? throw ValidationException::withMessages(['project' => 'Unknown project.']);
    }

    /**
     * @description The answer of an entry with its cookie.
     * @param Request $request
     * @param HelpdeskSession $session
     * @param Collection<int, HelpdeskProject> $projects
     * @param string $token
     * @param HelpdeskTicket|null $ticket The report of the link.
     * @return JsonResponse
     */
    private function entered(Request $request, HelpdeskSession $session, Collection $projects, string $token, ?HelpdeskTicket $ticket = null): JsonResponse
    {
        return $this->respond($this->describe($session, $projects, $ticket))->withCookie(HelpdeskCookie::issue($request, $token));
    }

    /**
     * @description Who is in: the address, the name of a contact, the projects (name and kind only).
     * @param HelpdeskSession $session
     * @param Collection<int, HelpdeskProject> $projects
     * @param HelpdeskTicket|null $ticket The report to show first (its link was opened).
     * @return array<string, mixed>
     */
    private function describe(HelpdeskSession $session, Collection $projects, ?HelpdeskTicket $ticket = null): array
    {
        return [
            'is_verified' => $session->isVerified(),
            'can_report' => $projects->isNotEmpty(),
            'ticket' => $ticket?->number ?? ($session->ticket_id === null ? null : HelpdeskTicket::query()->whereKey($session->ticket_id)->value('number')),
            'email' => $session->email,
            'name' => $this->contactName($session, $projects),
            'has_general' => $session->source === HelpdeskSession::SOURCE_EMAIL,
            'place' => (string) $session->place,
            'version' => (string) $session->version,
            'projects' => $projects->map(fn (HelpdeskProject $project) => ['id' => $project->public_id, 'name' => $project->name, 'type' => $project->type])->values()->all(),
        ];
    }

    /**
     * @description Name of the person who is in ('' for the code and for the link of a report).
     * @param HelpdeskSession $session
     * @param Collection<int, HelpdeskProject> $projects
     * @return string
     */
    private function contactName(HelpdeskSession $session, Collection $projects): string
    {
        if ($session->source === HelpdeskSession::SOURCE_BUTTON) {
            return (string) $session->reporter_name;
        }

        return $session->isVerified() ? (string) HelpdeskContact::query()->where('email', $session->email)
            ->whereIn('project_id', $projects->modelKeys())->orderBy('id')->value('name') : '';
    }

    /**
     * @description Rules of a typed address (ASCII only - see SaveProjectRequest::EMAIL_PATTERN).
     * @return array<int, string>
     */
    private static function emailRules(): array
    {
        return ['required', 'string', 'email', 'regex:' . SaveProjectRequest::EMAIL_PATTERN, 'max:190'];
    }

    /**
     * @description Language of the page (Czech for an unknown one).
     * @param Request $request `lang`.
     * @return string
     */
    private function lang(Request $request): string
    {
        $lang = $request->input('lang');

        return in_array($lang, self::LANGUAGES, true) ? $lang : self::LANGUAGES[0];
    }
}
