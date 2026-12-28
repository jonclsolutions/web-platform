<?php
/**
 * @file HelpdeskButtonController.php
 * @path app/Apps/Helpdesk/Http/Controllers/HelpdeskButtonController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The button "Nahlásit chybu" of the administration of a client (POST helpdesk/button): a
 *   request signed with the key of the project gets a one-time link to /helpdesk with the project, the
 *   person and the page filled in; a test only the name of the project.
 * @security No sign-in - the signature of the key (HMAC-SHA256 over "<timestamp>\n<nonce>\n<body>").
 *   At most MAX_SKEW_SECONDS from the clock, every nonce once, at most PER_MINUTE links of a project.
 *   Every refusal is the same 401 (also for an unknown id, with the same work done); its reason goes
 *   only to the server log.
 * @dependencies HelpdeskProject, HelpdeskSession, StatusReporter::sign(), PublicUrl.
 */

namespace App\Apps\Helpdesk\Http\Controllers;

use App\Apps\Helpdesk\Http\Requests\SaveProjectRequest;
use App\Apps\Helpdesk\Models\HelpdeskProject;
use App\Apps\Helpdesk\Models\HelpdeskSession;
use App\Http\Controllers\Controller;
use App\Support\Seo\PublicUrl;
use App\Support\SystemStatus\StatusReporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

class HelpdeskButtonController extends Controller
{
    /** @description Largest accepted body (bytes). */
    private const MAX_BYTES = 8192;

    /** @description Largest difference from the clock (seconds). */
    private const MAX_SKEW_SECONDS = 300;

    /** @description Most requests of one project in a minute. */
    private const PER_MINUTE = 30;

    /**
     * @description A one-time link, or the test of the key.
     * @param Request $request Signed body { format, email, name, page?, version?, lang? } or { format, test: true }.
     * @return JsonResponse { url } | { project }; 401 (not signed right), 422 (body), 429.
     */
    public function store(Request $request): JsonResponse
    {
        $body = $request->getContent();
        $project = strlen($body) > self::MAX_BYTES ? null : $this->projectOf($request, $body);
        if ($project === null) {
            return response()->json(['message' => 'The request is not valid.'], 401);
        }
        if (!RateLimiter::attempt("helpdesk-button:{$project->id}", self::PER_MINUTE, fn () => true)) {
            return response()->json(['message' => 'Too many requests.'], 429);
        }
        $data = json_decode($body, true);
        $data = is_array($data) ? $data : [];
        if (($data['test'] ?? false) === true) {
            return $this->respond(['project' => $project->name]);
        }
        $line = 'regex:' . SaveProjectRequest::LINE_PATTERN;
        $values = Validator::make($data, [
            'email' => ['required', 'string', 'email', 'regex:' . SaveProjectRequest::EMAIL_PATTERN, 'max:190'],
            'name' => ['required', 'string', 'max:160', $line],
            'page' => ['nullable', 'string', 'max:300', $line],
            'version' => ['nullable', 'string', 'max:60', $line],
            'lang' => ['nullable', 'string', 'max:8'],
        ])->validate();
        $lang = ($values['lang'] ?? '') === 'en' ? 'en' : 'cz';
        $token = HelpdeskSession::newButtonLink($project, [
            'email' => mb_strtolower($values['email']), 'reporter_name' => $values['name'], 'place' => $values['page'] ?? null, 'version' => $values['version'] ?? null, 'lang' => $lang,
        ]);
        $project->forceFill(['secret_used_at' => now()])->save();

        return $this->respond(['url' => PublicUrl::to('/helpdesk', $lang) . '#' . $token])->header('Cache-Control', 'no-store');
    }

    /**
     * @description The open project whose key signed the request, null = refused (reason in the log).
     * @param Request $request Headers X-Support-*.
     * @param string $body The exact body.
     * @return HelpdeskProject|null
     */
    private function projectOf(Request $request, string $body): ?HelpdeskProject
    {
        $id = (string) $request->header('X-Support-Id');
        $timestamp = (string) $request->header('X-Support-Timestamp');
        $nonce = (string) $request->header('X-Support-Nonce');
        if (!preg_match('/^' . HelpdeskProject::PUBLIC_ID_PREFIX . '[0-9a-f]{24}$/', $id) || !preg_match('/^\d{1,12}$/', $timestamp) || !preg_match('/^[0-9a-f]{32}$/', $nonce)
            || !preg_match('/^sha256=([0-9a-f]{64})$/', (string) $request->header('X-Support-Signature'), $signature)) {
            return $this->refuse('headers', '-', $request);
        }
        $project = HelpdeskProject::query()->where('public_id', $id)->first();
        // the same work for an unknown id, a project without a key and a closed one
        $usable = $project !== null && !$project->is_closed && $project->secret !== null;
        $key = $usable ? (string) $project->secret : bin2hex(random_bytes(32));
        $valid = hash_equals(StatusReporter::sign($key, $timestamp, $nonce, $body), $signature[1]);
        if (!$usable || !$valid) {
            return $this->refuse($usable ? 'signature' : 'project', $id, $request);
        }
        if (abs(now()->getTimestamp() - (int) $timestamp) > self::MAX_SKEW_SECONDS) {
            return $this->refuse('time', $id, $request);
        }

        return Cache::add("helpdesk-button-nonce:{$id}:{$nonce}", 1, 2 * self::MAX_SKEW_SECONDS + 60) ? $project : $this->refuse('replay', $id, $request);
    }

    /**
     * @description Writes the reason into the server log.
     * @return null
     */
    private function refuse(string $reason, string $id, Request $request): null
    {
        Log::warning("Helpdesk button refused ({$reason}), project {$id}, IP {$request->ip()}.");

        return null;
    }
}
