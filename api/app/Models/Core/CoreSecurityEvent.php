<?php
/**
 * @file CoreSecurityEvent.php
 * @path app/Models/Core/CoreSecurityEvent.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model and write logic of `core_security_events` - a diagnostic log of suspicious
 * activity (captcha failures, throttling, scanning, brute-force logins, ...), separate from
 * `core_logs` (audit log of the actions of logged-in users). Rows are created ONLY by the
 * backend through the static `record()` (no public POST endpoint).
 * @note BUCKETING: `record()` does NOT create a row per occurrence. Events are aggregated into
 * time windows (`BUCKET_SECONDS`) by a `fingerprint` (SHA-256 of the event type, IP, route and
 * window number) with an atomic `INSERT ... ON DUPLICATE KEY UPDATE`. During a real attack
 * (hundreds or thousands of requests a minute) an INSERT per request would overload the database
 * before the attacker is even recorded; with bucketing only a few rows a minute are created
 * (`occurrences` grows).
 * @note Security monitoring audit 2026-11-29:
 *   - states: new → reviewed / false_positive / confirmed_attack; a confirmed attack only goes on to
 *     attack_closed (it is evidence - SE-02), a closed attack stays closed;
 *   - retention (`scopeExpired()`): a confirmed attack is never purged, a closed one counts its
 *     retention from the closing (`reviewed_at`), everything else from `last_seen_at`;
 *   - only reviewed / false positive events can be deleted one by one (SE-04);
 *   - a reviewed / false positive event that occurs again in its window is new again (SE-07);
 *   - a critical event e-mails the accounts that asked for it (SecurityAlerts, SE-03).
 * @note "Who tries what" (issue #84, patch 1, 2026-12-02):
 *   - every request of an aggregated event is a row of `core_security_event_hits` (method, path,
 *     names of the query parameters, the `note` of the context) - one row per distinct request, at
 *     most MAX_HITS per event (`hits` counts the repeats), so the list shows what was tried;
 *   - the metadata of the first request (`requestMeta()`, key `_meta` of contextFromRequest()) go
 *     to `request_meta`, never into `context_data`;
 *   - the probing types (ROUTE_AGNOSTIC_EVENT_TYPES) aggregate over every path of one IP in a
 *     window - their paths are in the hits;
 *   - a repeated `injection_attempt` e-mails who asked for it (SecurityAlerts::probing(), patch 2);
 *   - the exploring types (PAYLOAD_TYPES) keep a sample of their first request (payloadSample(),
 *     key `_payload` of contextFromRequest(), patch 3) - never of a login or a public form, never
 *     of a request with a token or a cookie; removed after 30 days (expirePayloads()), a sysadmin
 *     reads it through the API (every view logged).
 * @dependencies App\Services\Security\SecurityAlerts (critical events).
 */

namespace App\Models\Core;

use App\Support\Realtime\AdminAudience;
use App\Support\Realtime\Realtime;
use App\Models\User;
use App\Services\Security\SecurityAlerts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CoreSecurityEvent extends Model
{
    /** @description Every state of the triage. */
    public const STATUSES = ['new', 'reviewed', 'false_positive', 'confirmed_attack', 'attack_closed'];

    /** @description States whose events can be deleted one by one - the others are or may be evidence. */
    public const DELETABLE_STATUSES = ['reviewed', 'false_positive'];

    /** @description States a new occurrence in the same window turns back to `new` (someone has to look again). */
    private const REOPENED_STATUSES = ['reviewed', 'false_positive'];

    /** @description Severity that needs no triage (not in the agenda nor the menu number - SE-05). */
    public const NO_TRIAGE_SEVERITY = 'info';

    /** @description Length of the aggregation window (bucket) of one fingerprint. */
    private const BUCKET_SECONDS = 300; // 5 minut

    /**
     * @description Event types whose fingerprint does NOT contain the `route`: aggregated over
     * ALL paths one IP tries in a window. Scanning tries many paths on purpose - a per-route
     * fingerprint would create one row per tried path.
     */
    private const ROUTE_AGNOSTIC_EVENT_TYPES = [
        'scan_probe', 'tool_signature', 'resource_enumeration', 'injection_attempt', 'malformed_request',
    ];

    /** @description Most rows of `core_security_event_hits` per event (distinct requests). */
    public const MAX_HITS = 50;

    /** @description Maximum length of the request_meta JSON. */
    private const META_MAX_LENGTH = 500;

    /** @description Event types of exploring that keep a sample of their first request (issue #84). */
    public const PAYLOAD_TYPES = ['scan_probe', 'method_not_allowed', 'path_traversal_attempt', 'injection_attempt', 'malformed_request'];

    /** @description Longest sample of a request (characters). */
    public const PAYLOAD_MAX_LENGTH = 2048;

    /** @description Paths whose requests may carry a password, a code or a token - never sampled. */
    private const PAYLOAD_DENIED_PATH = '#(^|/)(login|logout|refresh|forgot-password|reset-password|confirm-password|password|account-activation|code-request|confirm-link|two-factor|2fa)(/|$)#i';

    /** @description Words of keys whose value is hidden in a sample (alternation of a regex). */
    private const SECRET_WORDS = 'pass|pwd|secret|token|auth|key|card|iban|cvv|cvc|otp|code|signature|captcha|session|cookie|bearer';

    /** @description Replacement of a hidden value. */
    private const HIDDEN = '[hidden]';

    /** @description Most query parameter names kept of one request. */
    private const MAX_QUERY_KEYS = 10;

    /** @description Maximum length of the context_data JSON - a hard cap against PII / large payloads. */
    private const CONTEXT_MAX_LENGTH = 500;

    /** @description Max length of one string value when an over-long context is shortened. */
    private const CONTEXT_VALUE_MAX_LENGTH = 60;

    protected $fillable = [
        'fingerprint', 'event_type', 'severity', 'ip_address', 'user_agent',
        'route', 'method', 'user_id', 'occurrences', 'first_seen_at',
        'last_seen_at', 'status', 'notes', 'context_data', 'reviewed_by', 'reviewed_at',
    ];

    /** @description The sample of a request is read only through its sysadmin endpoint (issue #84). */
    protected $hidden = ['payload_sample', 'payload_hash'];

    protected $casts = [
        'first_seen_at' => 'datetime',
        'last_seen_at'  => 'datetime',
        'reviewed_at'   => 'datetime',
        'context_data'  => 'array',
        'request_meta'  => 'array',
        'occurrences'   => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @description Requests behind the event - distinct method + path + note (issue #84). */
    public function hits(): HasMany
    {
        return $this->hasMany(CoreSecurityEventHit::class, 'event_id');
    }

    /** @description Account that evaluated the event last (SE-06). */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * @description Events past their retention (the nightly purge, the manual purge and the impact of
     *   a shorter retention use the same rule): a confirmed attack never, a closed attack from its
     *   closing, every other event from its last occurrence.
     * @param Builder $query
     * @param Carbon $cutoff now() - retention days.
     * @return Builder
     */
    public function scopeExpired(Builder $query, Carbon $cutoff): Builder
    {
        return $query->where(function (Builder $q) use ($cutoff) {
            $q->where(function (Builder $other) use ($cutoff) {
                $other->whereNotIn('status', ['confirmed_attack', 'attack_closed'])->where('last_seen_at', '<', $cutoff);
            })->orWhere(function (Builder $closed) use ($cutoff) {
                $closed->where('status', 'attack_closed')
                    ->whereRaw('COALESCE(reviewed_at, last_seen_at) < ?', [$cutoff]);
            });
        });
    }

    /**
     * @description Events waiting for a triage - new and not informative (the agenda, the menu
     *   number and the `?preset=new` list count the same records, SE-05).
     * @param Builder $query
     * @return Builder
     */
    public function scopeAwaitingTriage(Builder $query): Builder
    {
        return $query->where('status', 'new')->where('severity', '!=', self::NO_TRIAGE_SEVERITY);
    }

    /**
     * @description A path with its secret parts hidden: a segment of 32+ letters and digits is a
     *   random token of a link (a secret link of a form, a signed address…) - the security log and
     *   its readers never get it (security audit 2026-12-22: a secret link of a public form was
     *   stored with every throttled / refused submission). Shorter segments (ids, slugs,
     *   words) stay, so the log still tells the pages apart.
     * @param string $path Path or the path part of an address.
     * @return string The path, a token replaced by `[token]`.
     */
    public static function maskTokens(string $path): string
    {
        return (string) preg_replace('#(?<=^|/)[A-Za-z0-9]{32,}(?=/|$)#', '[token]', $path);
    }

    /**
     * @description Builds the standard context of a security event from the HTTP request. Holds
     * NO request body / input data - only metadata (GDPR data minimization, CONTEXT_MAX_LENGTH).
     * The key `_meta` (requestMeta()) is taken out by record() into `request_meta`.
     * @param Request $request
     * @param array $extra Extra keys (e.g. 'note' with a short human-readable detail).
     * @return array
     */
    public static function contextFromRequest(Request $request, array $extra = []): array
    {
        return array_merge([
            'route'      => self::maskTokens($request->path()),
            'method'     => $request->method(),
            'user_agent' => $request->userAgent(),
            'user_id'    => $request->user()?->id,
            '_meta'      => self::requestMeta($request),
            '_payload'   => self::payloadSample($request),
        ], $extra);
    }

    /**
     * @description Short metadata of a request that tell a browser from a tool (issue #84): the
     *   Host it asked for, the Referer without its query (a link may carry a token), the type and
     *   length of the body, the language, the protocol and the NAMES of the query parameters. No
     *   values of the query, no body, no cookies.
     * @param Request $request
     * @return array<string, string|int>
     */
    public static function requestMeta(Request $request): array
    {
        $referer = (string) $request->headers->get('referer', '');
        $refererParts = $referer === '' ? false : parse_url($referer);
        $queryKeys = array_slice(array_map(
            fn ($key) => self::limit(self::printable((string) $key), 30),
            array_keys($request->query->all())
        ), 0, self::MAX_QUERY_KEYS);

        return array_filter([
            'host'            => self::limit(self::printable((string) $request->headers->get('host', '')), 100),
            'referer'         => is_array($refererParts)
                ? self::limit(self::printable(($refererParts['scheme'] ?? '') . '://' . ($refererParts['host'] ?? '') . self::maskTokens((string) ($refererParts['path'] ?? ''))), 120)
                : null,
            'content_type'    => self::limit(self::printable((string) $request->headers->get('content-type', '')), 60),
            'content_length'  => $request->headers->has('content-length') ? (int) $request->headers->get('content-length') : null,
            'accept_language' => self::limit(self::printable((string) $request->headers->get('accept-language', '')), 40),
            'protocol'        => self::limit((string) $request->server('SERVER_PROTOCOL', ''), 10),
            'query_keys'      => $queryKeys === [] ? null : implode(',', $queryKeys),
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * @description Records a security event - aggregated and atomic, without loading the database
     * on mass occurrence (see the class description).
     *
     * @param string $eventType Event type, e.g. 'captcha_failed', 'throttle_exceeded',
     * 'scan_probe', 'login_failed', 'login_brute_force_suspected', 'login_2fa_invalid',
     * 'login_2fa_exhausted'.
     * @param string $severity 'info' | 'warning' | 'critical'.
     * @param string|null $ip IP address of the client (usually $request->ip()).
     * @param array $context Optional short context (route, method, user_agent, user_id, note) -
     * usually from `contextFromRequest()`. NEVER the whole request payload / form body.
     * @return void
     */
    public static function record(
        string $eventType,
        string $severity = 'warning',
        ?string $ip = null,
        array $context = []
    ): void {
        $bucket = intdiv(now()->timestamp, self::BUCKET_SECONDS);
        // The route is part of the fingerprint, EXCEPT for ROUTE_AGNOSTIC_EVENT_TYPES ('scan_probe'):
        // there a fixed placeholder 'any' is used, so the aggregation spans every tried path.
        $route = $context['route'] ?? 'unknown';
        $fingerprintRoute = in_array($eventType, self::ROUTE_AGNOSTIC_EVENT_TYPES, true) ? 'any' : $route;
        $fingerprint = hash('sha256', $eventType . '|' . ($ip ?? 'unknown') . '|' . $fingerprintRoute . '|' . $bucket);

        // The metadata of the request have their own column (requestMeta()).
        $meta = is_array($context['_meta'] ?? null) ? $context['_meta'] : [];
        // The sample of the request - only of the exploring types (payloadSample()).
        $payload = in_array($eventType, self::PAYLOAD_TYPES, true) && is_array($context['_payload'] ?? null) ? $context['_payload'] : null;
        unset($context['_meta'], $context['_payload']);
        $contextJson = self::encodeContext($context);
        $metaJson = $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($metaJson !== null && ($metaJson === false || mb_strlen($metaJson) > self::META_MAX_LENGTH)) {
            $metaJson = null;
        }

        // Atomic upsert. Laravel builds
        // `INSERT ... ON DUPLICATE KEY UPDATE` on MySQL/MariaDB and `INSERT ... ON CONFLICT
        // (fingerprint) DO UPDATE` on SQLite (tests) - one atomic statement in both cases,
        // no race condition and no SELECT-then-UPDATE. `occurrences + 1` refers to the
        // stored row in both dialects.
        $now = now();
        DB::table('core_security_events')->upsert(
            [[
                'fingerprint'   => $fingerprint,
                'event_type'    => $eventType,
                'severity'      => $severity,
                'ip_address'    => $ip,
                'user_agent'    => self::limit($context['user_agent'] ?? null, 255),
                'route'         => self::limit($context['route'] ?? null, 255),
                'method'        => self::limit($context['method'] ?? null, 10),
                'user_id'       => $context['user_id'] ?? null,
                'occurrences'   => 1,
                'status'        => 'new',
                'context_data'  => $contextJson,
                'request_meta'  => $metaJson,
                'payload_sample' => $payload['sample'] ?? null,
                'payload_hash'  => $payload['hash'] ?? null,
                'payload_size'  => $payload['size'] ?? null,
                'first_seen_at' => $now,
                'last_seen_at'  => $now,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]],
            ['fingerprint'],
            [
                'occurrences'  => DB::raw('occurrences + 1'),
                'last_seen_at' => $now,
                'updated_at'   => $now,
                // A reviewed / false positive event that goes on is new again (SE-07) - the attack
                // may have continued after the review; a confirmed / closed attack keeps its state.
                'status'       => DB::raw("CASE WHEN status IN ('" . implode("','", self::REOPENED_STATUSES) . "') THEN 'new' ELSE status END"),
            ]
        );

        self::recordHit($fingerprint, $context, $meta, $now);

        // The number of the menu of who may see it, instantly (backlog B-02) - at most once per
        // 10 s (a scan records hundreds), never for the events without evaluation.
        if ($severity !== self::NO_TRIAGE_SEVERITY) {
            Realtime::signalAtMostEvery('security-events', 10, 'core.notifications.changed', [],
                fn () => AdminAudience::permission('core-security-view'));
        }

        if ($severity === 'critical') {
            SecurityAlerts::critical($eventType, $fingerprint);
        }
        // One IP keeps trying to inject attack code - e-mail to who asked for it (issue #84).
        if ($eventType === 'injection_attempt') {
            SecurityAlerts::probing($fingerprint);
        }
    }

    /**
     * @description Adds the request to the hits of its event: a repeated request counts up, a new
     *   one gets a row while the event has fewer than MAX_HITS. Never breaks the request - the
     *   event itself is already stored.
     * @param string $fingerprint Fingerprint of the event row.
     * @param array $context Context of record() (route, method, note).
     * @param array $meta Request metadata (query_keys).
     * @param Carbon $now Time of the request.
     * @return void
     */
    private static function recordHit(string $fingerprint, array $context, array $meta, Carbon $now): void
    {
        $path = $context['route'] ?? null;
        if (!is_string($path) || $path === '') {
            return;
        }
        try {
            $eventId = DB::table('core_security_events')->where('fingerprint', $fingerprint)->value('id');
            if ($eventId === null) {
                return;
            }
            $method = self::limit(is_string($context['method'] ?? null) ? $context['method'] : null, 10);
            $path = self::limit(self::printable($path), 255);
            $queryKeys = self::limit(is_string($meta['query_keys'] ?? null) ? $meta['query_keys'] : null, 255);
            $note = self::limit(is_string($context['note'] ?? null) ? self::printable($context['note']) : null, 120);
            $hitKey = hash('sha256', ($method ?? '') . '|' . $path . '|' . ($queryKeys ?? '') . '|' . ($note ?? ''));

            $updated = DB::table('core_security_event_hits')
                ->where('event_id', $eventId)->where('hit_key', $hitKey)
                ->update(['hits' => DB::raw('hits + 1'), 'last_at' => $now]);
            if ($updated === 0 && DB::table('core_security_event_hits')->where('event_id', $eventId)->count() < self::MAX_HITS) {
                // insertOrIgnore: two concurrent first requests - one row, the other is lost (fine).
                DB::table('core_security_event_hits')->insertOrIgnore([
                    'event_id' => $eventId, 'hit_key' => $hitKey, 'method' => $method, 'path' => $path,
                    'query_keys' => $queryKeys, 'note' => $note, 'hits' => 1, 'first_at' => $now, 'last_at' => $now,
                ]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @description Sample of a request of an exploring event (issue #84, patch 3): the method, the
     *   address with its query and at most PAYLOAD_MAX_LENGTH characters of the body - the values
     *   of keys that may hold a secret (SECRET_KEY) hidden, control characters removed - with the
     *   SHA-256 of the whole query + body and the size of the body.
     * @note None (null) for a request that may carry data of a real person: a login, password,
     *   activation or portal sign-in path (PAYLOAD_DENIED_PATH), a public form (middleware
     *   `public.form` - contact, orders, checkout…), and any request with a token or a cookie
     *   (a signed-in admin, client or visitor). Bots and probes send neither.
     * @param Request $request
     * @return array{sample: string, hash: string, size: int}|null
     */
    public static function payloadSample(Request $request): ?array
    {
        $path = ltrim($request->path(), '/');
        if ($request->bearerToken() !== null || $request->cookies->count() > 0 || preg_match(self::PAYLOAD_DENIED_PATH, $path)) {
            return null;
        }
        foreach ((array) ($request->route()?->gatherMiddleware() ?? []) as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'public.form')) {
                return null;
            }
        }
        $rawQuery = (string) $request->server('QUERY_STRING', '');
        $rawBody = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true) ? '' : (string) $request->getContent();
        $type = strtolower((string) $request->headers->get('content-type', ''));
        if (str_contains($type, 'multipart/form-data')) {
            // Fields only - the files are never read (their names are listed).
            $rawBody = (string) json_encode(self::redact($request->request->all()) + ['[files]' => array_keys($request->allFiles())], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $body = $rawBody;
        } else {
            $body = self::redactBody($rawBody, $type);
        }
        parse_str($rawQuery, $query);
        $queryText = $rawQuery === '' ? '' : '?' . urldecode(http_build_query(self::redact($query)));
        $sample = $request->method() . ' /' . self::maskTokens($path) . $queryText . ($body !== '' ? "\n\n" . $body : '');

        return [
            'sample' => mb_substr((string) preg_replace('/[^\P{C}\n\t]/u', '', mb_convert_encoding($sample, 'UTF-8', 'UTF-8')), 0, self::PAYLOAD_MAX_LENGTH),
            'hash'   => hash('sha256', $rawQuery . "\n" . $rawBody),
            'size'   => strlen($rawBody),
        ];
    }

    /**
     * @description Removes the samples older than the retention of samples (config
     *   security_monitoring.payload_retention_days), counted from the first request of the event;
     *   a confirmed or closed attack keeps its sample as evidence.
     * @return int Number of events whose sample was removed.
     */
    public static function expirePayloads(): int
    {
        $cutoff = now()->subDays(max(1, (int) config('security_monitoring.payload_retention_days', 30)));

        return self::query()
            ->whereNotNull('payload_sample')
            ->where('first_seen_at', '<', $cutoff)
            ->whereNotIn('status', ['confirmed_attack', 'attack_closed'])
            ->update(['payload_sample' => null, 'payload_hash' => null, 'payload_size' => null]);
    }

    /**
     * @description A body with the values of secrets hidden: JSON and form bodies by their keys,
     *   any other text by the patterns `key=value` / `"key": "value"` of SECRET_KEY.
     * @param string $raw Raw body.
     * @param string $type Content type (lower case).
     * @return string
     */
    private static function redactBody(string $raw, string $type): string
    {
        if ($raw === '') {
            return '';
        }
        $raw = mb_substr($raw, 0, self::PAYLOAD_MAX_LENGTH * 4);
        if (str_contains($type, 'json')) {
            $data = json_decode($raw, true);
            if (is_array($data)) {
                return (string) json_encode(self::redact($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            }
        }
        if (str_contains($type, 'x-www-form-urlencoded')) {
            parse_str($raw, $form);

            return urldecode(http_build_query(self::redact($form)));
        }
        $words = self::SECRET_WORDS;

        return (string) preg_replace(
            ["/((?:{$words})[\\w-]*\\s*=\\s*)[^&\\s]+/i", "/(\"(?:[\\w-]*(?:{$words})[\\w-]*)\"\\s*:\\s*)(\"[^\"]*\"|[^,}\\s]+)/i", "/(<([\\w:-]*(?:{$words})[\\w:-]*)[^>]*>)[^<]*/i"],
            ['$1' . self::HIDDEN, '$1"' . self::HIDDEN . '"', '$1' . self::HIDDEN],
            $raw
        );
    }

    /**
     * @description The values of the keys that may hold a secret replaced by HIDDEN (nested too).
     * @param array $data Query or body.
     * @param int $depth Current nesting (deeper than 8 is cut).
     * @return array
     */
    private static function redact(array $data, int $depth = 0): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (preg_match('/' . self::SECRET_WORDS . '/i', (string) $key)) {
                $out[$key] = self::HIDDEN;
            } elseif (is_array($value)) {
                $out[$key] = $depth < 8 ? self::redact($value, $depth + 1) : '…';
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @description Removes control characters (a header or path of an attacker must not break the
     *   admin or a log line) and invalid UTF-8.
     * @param string $value Value from the request.
     * @return string
     */
    private static function printable(string $value): string
    {
        $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');

        return (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $value);
    }

    /**
     * @description Encodes the event context as JSON of at most CONTEXT_MAX_LENGTH characters.
     *   An over-long context is shortened VALUE by value (every string cut to
     *   CONTEXT_VALUE_MAX_LENGTH) instead of cutting the JSON text.
     * @param array $context Context from record().
     * @return string|null JSON, or null for an empty / not encodable context.
     */
    private static function encodeContext(array $context): ?string
    {
        if (empty($context)) {
            return null;
        }

        $encoded = json_encode($context, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return null;
        }
        if (mb_strlen($encoded) <= self::CONTEXT_MAX_LENGTH) {
            return $encoded;
        }

        $shortened = array_map(
            fn ($value) => is_string($value) ? self::limit($value, self::CONTEXT_VALUE_MAX_LENGTH) : $value,
            $context
        );
        $encoded = json_encode($shortened, JSON_UNESCAPED_UNICODE);

        return mb_strlen($encoded) <= self::CONTEXT_MAX_LENGTH ? $encoded : json_encode(['_truncated' => true]);
    }

    /**
     * @description Cuts a string to the column length (null stays null).
     * @param string|null $value Value to store.
     * @param int $length Maximum length in characters.
     * @return string|null
     */
    private static function limit(?string $value, int $length): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $length);
    }
}
