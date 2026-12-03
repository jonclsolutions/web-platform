<?php
/**
 * @file Actor.php
 * @path app/Support/Audit/Actor.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Who is changing data right now (issue #82) - the author written to a record
 *   (HasAuthorship: created_by_* / updated_by_*) and later to its history:
 *   - `user`    a signed-in administrator - label = the e-mail of the account (kept as plain text,
 *               so it stays when the account is deleted - decision of the owner);
 *   - `public`  a request without a signed-in administrator: a visitor of the website, a customer
 *               of the e-shop, a client of the portal, a server reporting to JS Servery;
 *   - `system`  no request: the scheduler, a command, the queue (unless the job carries the actor
 *               that dispatched it - an import started by an admin is that admin);
 *   - `unknown` only the records that existed before the authorship was introduced.
 * @note One instance per request / job (scoped singleton, AppServiceProvider): startRequest() on
 *   RouteMatched, endRequest() on RequestHandled, fromJob() / endJob() around a queued job (the
 *   actor of the dispatch travels in the job payload; the state before the job comes back after
 *   it - a sync job runs inside its request). runAs() overrides it for a block of code.
 * @note `requestId()` - one id of the request / job, shared by every history row it writes (the
 *   link to its audit log row, a bulk action as one action).
 * @dependencies Illuminate\Http\Request, App\Models\User.
 */

namespace App\Support\Audit;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class Actor
{
    public const USER = 'user';
    public const SYSTEM = 'system';
    public const PUBLIC = 'public';
    public const UNKNOWN = 'unknown';

    /** @description Every type of an author (the API validates filters against it). */
    public const TYPES = [self::USER, self::SYSTEM, self::PUBLIC, self::UNKNOWN];

    /** @description Key of the actor in the payload of a queued job. */
    public const JOB_PAYLOAD_KEY = 'record_actor';

    /** @description Key of the request id of the dispatch in the payload of a queued job. */
    public const JOB_REQUEST_KEY = 'record_request_id';

    /** @var Request|null The request being handled (null = no request: system). */
    private ?Request $request = null;

    /** @var array{type: string, label: string, id: int|null}|null Actor set explicitly (runAs, a job). */
    private ?array $override = null;

    /** @var string|null Id of the current request / job. */
    private ?string $requestId = null;

    /** @var array<int, array{0: Request|null, 1: array|null, 2: string|null}> State before each running job (a sync job runs inside a request). */
    private array $stack = [];

    /**
     * @description A request reached its route - its user (if any) is the actor from now on.
     * @param Request $request
     * @return void
     */
    public function startRequest(Request $request): void
    {
        $this->request = $request;
        $this->override = null;
        $this->requestId = (string) Str::uuid();
    }

    /**
     * @description The request was answered - back to "system" (the next test request, the code
     *   after it in a long-running process).
     * @return void
     */
    public function endRequest(): void
    {
        $this->request = null;
        $this->override = null;
        $this->requestId = null;
    }

    /**
     * @description A queued job starts: the actor of its dispatch (payload), else system; the
     *   request id of its dispatch, so the changes of the job link to the log row of the action
     *   that started it (a new id for a job dispatched outside a request).
     * @param array|null $actor Actor from the job payload.
     * @param mixed $requestId Request id from the job payload.
     * @return void
     */
    public function fromJob(?array $actor, mixed $requestId = null): void
    {
        $this->stack[] = [$this->request, $this->override, $this->requestId];
        $this->request = null;
        $this->override = self::valid($actor) ? $actor : null;
        $this->requestId = is_string($requestId) && Str::isUuid($requestId) ? $requestId : (string) Str::uuid();
    }

    /**
     * @description The queued job ended - back to the state before it (the request a sync job ran
     *   in, or nothing in a worker).
     * @return void
     */
    public function endJob(): void
    {
        [$this->request, $this->override, $this->requestId] = array_pop($this->stack) ?? [null, null, null];
    }

    /**
     * @description The current actor.
     * @return array{type: string, label: string, id: int|null}
     */
    public function current(): array
    {
        if ($this->override !== null) {
            return $this->override;
        }
        if ($this->request !== null) {
            $user = $this->request->user();

            return $user instanceof User ? self::ofUser($user) : self::of(self::PUBLIC);
        }

        return self::of(self::SYSTEM);
    }

    /**
     * @description Id of the current request / job (null outside of both - a command, a test).
     * @return string|null
     */
    public function requestId(): ?string
    {
        return $this->requestId;
    }

    /**
     * @description Runs a block of code as another actor (e.g. a command acting for an admin).
     * @param array{type: string, label: string, id: int|null} $actor
     * @param callable $callback
     * @return mixed What the callback returns.
     */
    public function runAs(array $actor, callable $callback): mixed
    {
        $previous = $this->override;
        $this->override = self::valid($actor) ? $actor : self::of(self::SYSTEM);
        try {
            return $callback();
        } finally {
            $this->override = $previous;
        }
    }

    /**
     * @description The actor of an administrator account.
     * @param User $user
     * @return array{type: string, label: string, id: int|null}
     */
    public static function ofUser(User $user): array
    {
        return ['type' => self::USER, 'label' => mb_substr((string) $user->user_email, 0, 255), 'id' => (int) $user->id];
    }

    /**
     * @description An actor without an account (system, public, unknown) - its label is its type.
     * @param string $type
     * @return array{type: string, label: string, id: int|null}
     */
    public static function of(string $type): array
    {
        return ['type' => $type, 'label' => $type, 'id' => null];
    }

    /**
     * @description Whether a value is an actor of a known type (a job payload is data).
     * @param mixed $actor
     * @return bool
     */
    private static function valid(mixed $actor): bool
    {
        return is_array($actor)
            && in_array($actor['type'] ?? null, self::TYPES, true)
            && is_string($actor['label'] ?? null)
            && (($actor['id'] ?? null) === null || is_int($actor['id']));
    }
}
