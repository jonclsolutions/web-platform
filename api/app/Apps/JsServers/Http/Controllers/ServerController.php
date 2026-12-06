<?php
/**
 * @file ServerController.php
 * @path app/Apps/JsServers/Http/Controllers/ServerController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Registered servers of JS Servery (sysadmin only - middleware `sysadmin` of the
 *   routes): the list, one server, adding (a new public id and key), editing the name / domain /
 *   own note (issue #89),
 *   blocking (its reports are refused), a new key and deleting.
 * @note The key is shown ONCE - in the answer of adding and of a new key (`data.credentials`: the id,
 *   the key, the address of the endpoint and the ready `.env` block of the client); those answers
 *   are `Cache-Control: no-store`. It is never logged and never in another answer.
 * @note A new key, blocking and deleting are confirmed with the own password first
 *   (RequiresPasswordConfirmation, scopes `js-servers-key:<id>` / `js-servers-block:<id>` /
 *   `js-servers-delete:<id>`) - a new key stops the reports of the server until its `.env` gets it,
 *   blocking stops watching it (and closes its problems), deleting removes its history. Letting a
 *   blocked server report again needs no password.
 * @note A change of the name / domain is logged with the old and the new value.
 * @note Blocking or deleting a server closes its problems in the next run of the e-mails
 *   (ServerAlerts): the sysadmins told about them get the resolved e-mail saying why.
 * @dependencies JsServersServer, ServerRequest, ServerResource, LogsActivity, RequiresPasswordConfirmation,
 *   config js-servers.max_servers / report_path, app.url.
 */

namespace App\Apps\JsServers\Http\Controllers;

use App\Apps\JsServers\Http\Requests\ServerRequest;
use App\Apps\JsServers\Http\Resources\ServerResource;
use App\Apps\JsServers\Models\JsServersLog;
use App\Apps\JsServers\Models\JsServersServer;
use App\Http\Controllers\Controller;
use App\Traits\LogsActivity;
use App\Traits\RequiresPasswordConfirmation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServerController extends Controller
{
    use LogsActivity;
    use RequiresPasswordConfirmation;

    /** @description Module of the log rows. */
    public const LOG_MODULE = 'JsServersServer';

    /**
     * @description Every registered server, by name.
     * @return JsonResponse { data: server[] }
     */
    public function index(): JsonResponse
    {
        return $this->respond(ServerResource::collection(
            JsServersServer::query()->orderBy('name')->orderBy('id')->limit((int) config('js-servers.max_servers'))->get()
        ));
    }

    /**
     * @description One server.
     * @param string $id Id (digits).
     * @return JsonResponse { data: server } | 404
     */
    public function show(string $id): JsonResponse
    {
        return $this->respond(new ServerResource($this->find($id)));
    }

    /**
     * @description Adds a server: a new public id and key, shown once.
     * @param ServerRequest $request { name, domain, note? }
     * @return JsonResponse 201 { data: { server, credentials } } | 422 (also SERVER_LIMIT)
     */
    public function store(ServerRequest $request): JsonResponse
    {
        if (JsServersServer::query()->count() >= (int) config('js-servers.max_servers')) {
            return response()->json(['message' => 'The most servers are registered already.', 'error_code' => 'SERVER_LIMIT'], 422);
        }

        $server = new JsServersServer($request->validated());
        $server->report_id = JsServersServer::newReportId();
        $server->secret = JsServersServer::newSecret();
        $server->save();
        $this->logAction($request, JsServersLog::class, 'create', self::LOG_MODULE,
            "Server added: {$server->name} ({$server->domain}), id {$server->report_id}", (int) $server->id, 'JsServersServer');

        return $this->withCredentials($server, 201);
    }

    /**
     * @description Changes the name, the domain and the note of a server (the id and the key stay);
     *   one log row per change - the text of the note is not logged.
     * @param ServerRequest $request { name, domain, note? }
     * @param string $id Id (digits).
     * @return JsonResponse { data: server } | 404 | 422
     */
    public function update(ServerRequest $request, string $id): JsonResponse
    {
        $server = $this->find($id);
        $before = "{$server->name} ({$server->domain})";
        $server->fill($request->validated());
        if ($server->isDirty()) {
            $identity = $server->isDirty(['name', 'domain']);
            $noteChanged = $server->isDirty('note');
            $server->save();
            // the log says that the note changed, never its text (the history of the record has it)
            $description = $identity
                ? "Server changed: {$before} → {$server->name} ({$server->domain})" . ($noteChanged ? ', note changed' : '')
                : "Note of the server changed: {$server->name} ({$server->domain})";
            $this->logAction($request, JsServersLog::class, 'update', self::LOG_MODULE, $description, (int) $server->id, 'JsServersServer');
        }

        return $this->respond(new ServerResource($server));
    }

    /**
     * @description Blocks a server (its reports are refused; confirmed with the own password) or
     *   lets it report again (no password). `blocked_at` remembers when - the history shows no
     *   silent hours while it is blocked.
     * @param Request $request { blocked: bool }
     * @param string $id Id (digits).
     * @return JsonResponse { data: server } | 403 PASSWORD_CONFIRMATION_REQUIRED | 404 | 422
     */
    public function block(Request $request, string $id): JsonResponse
    {
        $blocked = (bool) $request->validate(['blocked' => ['required', 'boolean']])['blocked'];
        $server = $this->find($id);
        if ($server->is_blocked !== $blocked) {
            if ($blocked && ($refused = $this->requirePasswordConfirmation($request, "js-servers-block:{$server->id}"))) {
                return $refused;
            }
            $server->is_blocked = $blocked;
            $server->blocked_at = $blocked ? now() : null;
            $server->save();
            $this->logAction($request, JsServersLog::class, $blocked ? 'block' : 'unblock', self::LOG_MODULE,
                ($blocked ? 'Server blocked: ' : 'Server unblocked: ') . "{$server->name} ({$server->domain})", (int) $server->id, 'JsServersServer');
        }

        return $this->respond(new ServerResource($server));
    }

    /**
     * @description Makes a new key of a server (the old one stops working at once), shown once;
     *   confirmed with the own password.
     * @param Request $request Signed-in sysadmin.
     * @param string $id Id (digits).
     * @return JsonResponse { data: { server, credentials } } | 403 PASSWORD_CONFIRMATION_REQUIRED | 404
     */
    public function rotate(Request $request, string $id): JsonResponse
    {
        $server = $this->find($id);
        if ($refused = $this->requirePasswordConfirmation($request, "js-servers-key:{$server->id}")) {
            return $refused;
        }

        $server->secret = JsServersServer::newSecret();
        $server->secret_rotated_at = now();
        $server->save();
        $this->logAction($request, JsServersLog::class, 'key_rotated', self::LOG_MODULE,
            "New key of the server {$server->name} ({$server->domain}) - the old one no longer works", (int) $server->id, 'JsServersServer');

        return $this->withCredentials($server, 200);
    }

    /**
     * @description Deletes a server (and with it its history); confirmed with the own password.
     * @param Request $request Signed-in sysadmin.
     * @param string $id Id (digits).
     * @return JsonResponse 204 | 403 PASSWORD_CONFIRMATION_REQUIRED | 404
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $server = $this->find($id);
        if ($refused = $this->requirePasswordConfirmation($request, "js-servers-delete:{$server->id}")) {
            return $refused;
        }

        $server->delete();
        $this->logAction($request, JsServersLog::class, 'hard_delete', self::LOG_MODULE,
            "Server deleted: {$server->name} ({$server->domain}), id {$server->report_id}", (int) $server->id, 'JsServersServer');

        return response()->json(null, 204);
    }

    /**
     * @description A server by its id, 404 for anything else than a known id.
     * @param string $id Id from the URL.
     * @return JsServersServer
     */
    private function find(string $id): JsServersServer
    {
        $server = ctype_digit($id) && strlen($id) <= 18 ? JsServersServer::query()->find((int) $id) : null;
        abort_if($server === null, 404, 'Not found.');

        return $server;
    }

    /**
     * @description The answer that shows the key once: `{ data: { server, credentials } }` - the id,
     *   the key, the address of the endpoint and the `.env` block of the client; never stored by a
     *   browser or a proxy (`no-store`).
     * @param JsServersServer $server Server with its fresh key.
     * @param int $status HTTP status.
     * @return JsonResponse
     */
    private function withCredentials(JsServersServer $server, int $status): JsonResponse
    {
        $url = rtrim((string) config('app.url'), '/') . (string) config('js-servers.report_path');
        $credentials = [
            'report_id' => $server->report_id,
            'key'       => $server->secret,
            'url'       => $url,
            'env'       => "STATUS_REPORT_URL={$url}\nSTATUS_REPORT_ID={$server->report_id}\nSTATUS_REPORT_KEY={$server->secret}\n",
        ];

        return response()->json(['data' => ['server' => (new ServerResource($server))->resolve(), 'credentials' => $credentials]], $status)
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }
}
