<?php
/**
 * @file CoreSecurityEventController.php
 * @path app/Http/Controllers/Api/Core/CoreSecurityEventController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Admin reading/triage of security monitoring (core_security_events).
 * Writing (`CoreSecurityEvent::record()`) happens exclusively internally from the backend (captcha,
 * throttle, scanning, ...) - this controller DOES NOT have `store()` and no public POST route
 * (like the audit logs, which the browser cannot write either).
 *
 * @note Without the trash/restore concept - these records are diagnostics, not a business entity
 * that makes sense to restore. Deletion (`destroy`/`purge`) is therefore directly permanent.
 * @note Security monitoring audit 2026-11-29 (SE-01 - SE-08):
 *   - triage: a confirmed attack only goes on to `attack_closed`, a closed attack keeps its state
 *     (422 ATTACK_STATUS_LOCKED); `attack_closed` only from a confirmed attack (422
 *     ATTACK_NOT_CONFIRMED); who and when is stored (`reviewed_by` / `reviewed_at`);
 *     `apply_to_similar` evaluates the other new events of the same type from the same IP as well;
 *   - one by one only reviewed / false positive events are deleted (422 EVENT_NOT_DELETABLE);
 *   - the purge keeps the confirmed attacks (CoreSecurityEvent::scopeExpired());
 *   - `?preset=new` = waiting for a triage (new, not informative - the agenda / menu number);
 *   - at most 100 rows a page, `%` / `_` of the IP filter are plain characters, statistics of
 *     1 - 90 days; `date_to` without a time is the whole day.
 * @note Who tries what (issue #84, patch 2):
 *   - the detail carries the hits of the event (every distinct request), its request metadata and
 *     the network of its IP (`network`, IpNetwork - local DB-IP Lite);
 *   - `actor` = everything one IP (or one account) did: summary, guess bot / person, timeline;
 *   - `overview` = top actors, tried paths, User-Agents and networks of the last 1 / 7 days;
 *   - `?preset=probing` = the events of exploring the server (PROBING_TYPES);
 *   - `payload` = the sample of the first request of an exploring event (patch 3) - the sysadmin
 *     only (route middleware), every view written to the audit log.
 * @note The bot / person guess (actorKind()) is a hint for the triage, not a verdict: an account
 *   or attempts by hand from an ordinary network = person, a tool, a data centre or only
 *   automatic probes = bot, the rest unclear.
 * @dependencies CoreSecurityEvent (scopes expired / awaitingTriage), CoreSecurityEventResource,
 *   IpNetwork.
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\Core\CoreSecurityEvent\UpdateCoreSecurityEventRequest;
use App\Http\Resources\Core\CoreSecurityEventResource;
use App\Models\Core\CoreLog;
use App\Models\Core\CoreSecurityEvent;
use App\Models\User;
use App\Services\Security\IpNetwork;
use App\Models\Core\CoreSecuritySetting;
use App\Support\Time\AppTime;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use App\Traits\AppliesSafeSorting;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;

class CoreSecurityEventController extends Controller
{
    use LogsActivity, AppliesSafeSorting;

    /** Most rows of one page of the list. */
    private const MAX_PER_PAGE = 100;

    /** Longest period of the volume chart (days). */
    private const MAX_STATS_DAYS = 90;

    /** Event types of exploring the server - the list preset `probing` (issue #84). */
    public const PROBING_TYPES = [
        'scan_probe', 'method_not_allowed', 'tool_signature', 'resource_enumeration',
        'injection_attempt', 'malformed_request', 'path_traversal_attempt',
    ];

    /** Types a bot produces on its own (paths of other systems, wrong methods, limits). */
    private const AUTOMATIC_TYPES = ['scan_probe', 'method_not_allowed', 'throttle_exceeded', 'csp_violation', 'unauthenticated_access_attempt'];

    /** Types of trying by hand (inputs, other people's IDs, malformed requests). */
    private const HAND_TYPES = ['injection_attempt', 'resource_enumeration', 'malformed_request', 'path_traversal_attempt'];

    /** Most events of the timeline of one actor. */
    private const MAX_ACTOR_EVENTS = 200;

    /** Rows of each list of the overview. */
    private const OVERVIEW_TOP = 10;

    /** Periods of the overview (days). */
    private const OVERVIEW_DAYS = [1, 7];

    /** Most distinct IPs whose network the overview looks up. */
    private const MAX_NETWORK_LOOKUPS = 5000;

    /**
     * @description Fields the security events may be filtered by with the conditions of the filter builder
     *   (ListFilter); the day of the event is the day it was last seen.
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id'           => ListField::number('id'),
            'event_type'   => ListField::choice('event_type'),
            'severity'     => ListField::choice('severity'),
            'status'       => ListField::choice('status', CoreSecurityEvent::STATUSES),
            'ip_address'   => ListField::text('ip_address'),
            'last_seen_at' => ListField::date('last_seen_at'),
        ];
    }

    /**
     * @description Paginated overview of security events with filters for triage.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(self::MAX_PER_PAGE, (int) $request->input('per_page', 15)));
        $query = CoreSecurityEvent::query()->with(['user:id,full_name,user_email', 'reviewer:id,full_name']);

        if ($request->filled('id')) {
            $query->where('id', $request->input('id'));
        }
        if ($request->filled('event_type')) {
            $query->where('event_type', $request->input('event_type'));
        }
        if ($request->filled('severity')) {
            $query->where('severity', $request->input('severity'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('ip_address')) {
            $query->where('ip_address', 'like', '%' . addcslashes(mb_substr((string) $request->input('ip_address'), 0, 45), '%_\\') . '%');
        }
        // the list filter takes a date-time; the report period (whole days) is applied by respondReport()
        if (!$this->isReportRequest($request)) {
            if ($request->filled('date_from')) {
                $query->where('last_seen_at', '>=', $request->input('date_from'));
            }
            if ($request->filled('date_to')) {
                // a date without a time (the date filter of the admin) means the whole day
                $dateTo = (string) $request->input('date_to');
                $query->where('last_seen_at', '<=', preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dateTo) ? "{$dateTo} 23:59:59" : $dateTo);
            }
        }

        // Conditions of the filter builder (field · operator · value, ListFilter).
        ListFilter::apply($query, $request, $this->filterFields());

        $this->applySorting($query, $request, 'last_seen_at', 'desc');

        // list preset of a calendar link ("waiting for you" - the same records as its counter)
        match ($request->input('preset')) {
            'new' => $query->awaitingTriage(),
            'probing' => $query->whereIn('event_type', self::PROBING_TYPES),
            default => null,
        };

        // admin charts and reports: only the chart columns and the date of the chosen period
        if ($this->isReportRequest($request)) {
            return $this->respondReport($request, $query, CoreSecurityEventResource::class, ['event_type', 'severity', 'status'], 'last_seen_at');
        }

        $noPagination = filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN);
        if ($noPagination) {
            return $this->respond(CoreSecurityEventResource::collection($query->get()));
        }
        $data = $query->paginate($perPage);

        return $this->respondPaginated($data, CoreSecurityEventResource::class);
    }

    /**
     * @description Detail of a single security event.
     */
    public function show($id): JsonResponse
    {
        $event = CoreSecurityEvent::with([
            'user:id,full_name,user_email', 'reviewer:id,full_name',
            'hits' => fn ($q) => $q->orderBy('first_at')->orderBy('id'),
        ])->findOrFail($id);

        return $this->respond(new CoreSecurityEventResource($event), 200, [
            // other new events of the same type from the same IP (the triage can evaluate them too)
            'similar_new_count' => $this->similarNew($event)->count(),
        ]);
    }

    /**
     * @description The sample of the first request of an exploring event (issue #84): the method,
     *   the address with its query and at most 2 KB of its body (secrets hidden), the SHA-256 of
     *   the whole query + body and the size of the body. Sysadmin only; every view is logged.
     * @param Request $request
     * @param int|string $id Id of the event.
     * @return JsonResponse 404 when the event has no sample (none taken or already removed).
     */
    public function payload(Request $request, $id): JsonResponse
    {
        $event = CoreSecurityEvent::findOrFail($id);
        if ($event->payload_sample === null) {
            return response()->json(['message' => 'The event has no sample of its request.', 'error_code' => 'NO_PAYLOAD'], 404);
        }
        $this->logAction(
            $request,
            CoreLog::class,
            'security_event_payload_viewed',
            'Core',
            "Sample of the request of security event #{$event->id} ({$event->event_type}, IP: {$event->ip_address}) was viewed.",
            $event->id,
            'CoreSecurityEvent'
        );

        return $this->respond([
            'sample' => $event->payload_sample,
            'hash' => $event->payload_hash,
            'size' => $event->payload_size,
            'retention_days' => (int) config('security_monitoring.payload_retention_days', 30),
        ]);
    }

    /**
     * @description Everything one actor did - an IP address (`?ip=`) or an account (`?user_id=`)
     *   (issue #84): its network, a summary (events, occurrences, first / last time, types, tools,
     *   bot / person guess) and the timeline of its events (newest first, at most MAX_ACTOR_EVENTS).
     * @param Request $request ip or user_id.
     * @return JsonResponse 422 without a valid IP or account id.
     */
    public function actor(Request $request): JsonResponse
    {
        $ip = (string) $request->input('ip', '');
        $userId = (int) $request->input('user_id', 0);
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return response()->json(['message' => 'Not an IP address.', 'error_code' => 'INVALID_ACTOR'], 422);
        }
        if ($ip === '' && $userId <= 0) {
            return response()->json(['message' => 'An IP address or an account is required.', 'error_code' => 'INVALID_ACTOR'], 422);
        }
        $scope = fn ($q) => $ip !== '' ? $q->where('ip_address', $ip) : $q->where('user_id', $userId);

        $events = CoreSecurityEvent::query()->where($scope)
            ->withCount('hits')
            ->orderByDesc('last_seen_at')->orderByDesc('id')
            ->limit(self::MAX_ACTOR_EVENTS)
            ->get(['id', 'event_type', 'severity', 'status', 'ip_address', 'user_id', 'route', 'occurrences', 'first_seen_at', 'last_seen_at', 'context_data']);
        $totals = CoreSecurityEvent::query()->where($scope)
            ->selectRaw('event_type, CAST(SUM(occurrences) AS UNSIGNED) as total, COUNT(*) as events, MIN(first_seen_at) as first_at, MAX(last_seen_at) as last_at')
            ->groupBy('event_type')->get();
        $tools = CoreSecurityEvent::query()->where($scope)->where('event_type', 'tool_signature')->get(['context_data'])
            ->map(fn ($event) => is_array($event->context_data) ? ($event->context_data['note'] ?? null) : null)
            ->filter()->map(fn ($note) => (string) preg_replace('/^tool: /', '', (string) $note))->unique()->values();
        $accountIds = $ip !== ''
            ? CoreSecurityEvent::where('ip_address', $ip)->whereNotNull('user_id')->distinct()->pluck('user_id')
            : collect([$userId]);
        $accounts = User::withTrashed()->whereIn('id', $accountIds)->get(['id', 'full_name']);
        $ips = $ip !== ''
            ? collect([$ip])
            : CoreSecurityEvent::where('user_id', $userId)->whereNotNull('ip_address')->distinct()->limit(50)->pluck('ip_address');
        $network = $ip !== '' ? IpNetwork::lookup($ip) : null;
        $types = $totals->mapWithKeys(fn ($row) => [$row->event_type => (int) $row->total])->all();
        arsort($types);

        return $this->respond([
            'actor' => [
                'ip' => $ip !== '' ? $ip : null,
                'user_id' => $userId > 0 ? $userId : null,
                'accounts' => $accounts->map(fn ($account) => ['id' => $account->id, 'full_name' => $account->full_name])->values(),
                'ips' => $ips->values(),
                'network' => $network,
            ],
            'summary' => [
                'events' => (int) $totals->sum('events'),
                'occurrences' => (int) $totals->sum('total'),
                // raw aggregates come without a zone - UTC as stored (issue #86)
                'first_seen_at' => AppTime::api($totals->min('first_at')),
                'last_seen_at' => AppTime::api($totals->max('last_at')),
                'types' => $types,
                'tools' => $tools,
                'kind' => $this->actorKind(array_keys($types), $network, $accounts->isNotEmpty(), $tools->isNotEmpty()),
            ],
            'events' => $events->map(fn ($event) => [
                'id' => $event->id, 'event_type' => $event->event_type, 'severity' => $event->severity,
                'status' => $event->status, 'ip_address' => $event->ip_address, 'route' => $event->route,
                'occurrences' => $event->occurrences, 'hits_count' => $event->hits_count,
                'note' => is_array($event->context_data) ? ($event->context_data['note'] ?? null) : null,
                'first_seen_at' => $event->first_seen_at, 'last_seen_at' => $event->last_seen_at,
            ])->values(),
        ]);
    }

    /**
     * @description Who explores the server (issue #84): over the last `days` (1 or 7) the top
     *   actors (IP: network, events, occurrences, types, bot / person guess), tried paths (from
     *   the hits), User-Agents and networks, plus the count of actors by the guess.
     * @param Request $request days (1 or 7, default 7).
     * @return JsonResponse
     */
    public function overview(Request $request): JsonResponse
    {
        $days = in_array((int) $request->input('days', 7), self::OVERVIEW_DAYS, true) ? (int) $request->input('days', 7) : 7;
        $from = Carbon::now()->subDays($days);
        $inPeriod = fn ($q) => $q->where('last_seen_at', '>=', $from)->whereNotNull('ip_address');

        // Per IP and type - the actors are put together here (one query, any number of events).
        $rows = CoreSecurityEvent::query()->where($inPeriod)
            ->selectRaw('ip_address, event_type, CAST(SUM(occurrences) AS UNSIGNED) as total, COUNT(*) as events, MAX(user_id) as user_id, MAX(last_seen_at) as last_at')
            ->groupBy('ip_address', 'event_type')->get();
        $tools = CoreSecurityEvent::query()->where($inPeriod)->where('event_type', 'tool_signature')->distinct()->pluck('ip_address')->flip();

        $actors = [];
        foreach ($rows as $row) {
            $ip = (string) $row->ip_address;
            $actors[$ip] ??= ['ip' => $ip, 'events' => 0, 'occurrences' => 0, 'types' => [], 'signed_in' => false, 'last_seen_at' => ''];
            $actors[$ip]['events'] += (int) $row->events;
            $actors[$ip]['occurrences'] += (int) $row->total;
            $actors[$ip]['types'][$row->event_type] = (int) $row->total;
            $actors[$ip]['signed_in'] = $actors[$ip]['signed_in'] || $row->user_id !== null;
            $actors[$ip]['last_seen_at'] = max($actors[$ip]['last_seen_at'], (string) $row->last_at);
        }
        uasort($actors, fn ($a, $b) => [$b['occurrences'], $b['last_seen_at']] <=> [$a['occurrences'], $a['last_seen_at']]);

        $kinds = ['bot' => 0, 'person' => 0, 'unclear' => 0];
        $networks = [];
        $lookups = 0;
        foreach ($actors as $ip => $actor) {
            $network = $lookups++ < self::MAX_NETWORK_LOOKUPS ? IpNetwork::lookup((string) $ip) : null;
            $kind = $this->actorKind(array_keys($actor['types']), $network, $actor['signed_in'], isset($tools[$ip]));
            $kinds[$kind]++;
            $types = $actor['types'];
            arsort($types);
            $actors[$ip] = ['network' => $network, 'kind' => $kind, 'types' => $types, 'last_seen_at' => AppTime::api($actor['last_seen_at'])] + $actor;
            if ($network !== null) {
                $key = (string) ($network['asn'] ?? $network['org'] ?? '?');
                $networks[$key] ??= ['asn' => $network['asn'], 'org' => $network['org'], 'country' => $network['country'], 'hosting' => $network['hosting'], 'actors' => 0, 'occurrences' => 0];
                $networks[$key]['actors']++;
                $networks[$key]['occurrences'] += $actor['occurrences'];
            }
        }
        uasort($networks, fn ($a, $b) => [$b['actors'], $b['occurrences']] <=> [$a['actors'], $a['occurrences']]);

        $paths = DB::table('core_security_event_hits as h')
            ->join('core_security_events as e', 'e.id', '=', 'h.event_id')
            ->where('e.last_seen_at', '>=', $from)
            ->selectRaw('h.path, CAST(SUM(h.hits) AS UNSIGNED) as total, COUNT(DISTINCT e.ip_address) as actors')
            ->groupBy('h.path')->orderByDesc('total')->orderBy('h.path')->limit(self::OVERVIEW_TOP)->get()
            ->map(fn ($row) => ['path' => $row->path, 'hits' => (int) $row->total, 'actors' => (int) $row->actors]);
        $agents = CoreSecurityEvent::query()->where($inPeriod)->whereNotNull('user_agent')
            ->selectRaw('user_agent, CAST(SUM(occurrences) AS UNSIGNED) as total, COUNT(DISTINCT ip_address) as actors')
            ->groupBy('user_agent')->orderByDesc('total')->orderBy('user_agent')->limit(self::OVERVIEW_TOP)->get()
            ->map(fn ($row) => ['user_agent' => $row->user_agent, 'occurrences' => (int) $row->total, 'actors' => (int) $row->actors]);

        return $this->respond([
            'days' => $days,
            'kinds' => $kinds,
            'actors' => array_values(array_slice($actors, 0, self::OVERVIEW_TOP)),
            'paths' => $paths->values(),
            'agents' => $agents->values(),
            'networks' => array_values(array_slice($networks, 0, self::OVERVIEW_TOP)),
            'ip_database' => IpNetwork::available(),
        ]);
    }

    /**
     * @description Guess whether an actor is a bot or a person (see the class @note).
     * @param string[] $types Event types of the actor.
     * @param array|null $network IpNetwork::lookup() of its IP.
     * @param bool $signedIn An account of the application is involved.
     * @param bool $tool A scanning tool was recognised.
     * @return string 'bot' | 'person' | 'unclear'
     */
    private function actorKind(array $types, ?array $network, bool $signedIn, bool $tool): string
    {
        if ($signedIn) {
            return 'person';
        }
        if ($tool || ($network['hosting'] ?? false)) {
            return 'bot';
        }
        if ($network !== null && array_intersect($types, self::HAND_TYPES) !== []) {
            return 'person';
        }
        if ($types !== [] && array_diff($types, self::AUTOMATIC_TYPES) === []) {
            return 'bot';
        }

        return 'unclear';
    }


    /**
     * @description Triage action - status change (new/reviewed/false_positive/confirmed_attack)
     * and an optional administrator note. Does not modify the diagnostic data itself
     * (event_type, ip, occurrences...) - only the administrative layer above them.
     */
    public function update(UpdateCoreSecurityEventRequest $request, $id): JsonResponse
    {
        $event = CoreSecurityEvent::findOrFail($id);
        $previousStatus = $event->status;
        $validated = $request->validated();
        $status = $validated['status'] ?? $previousStatus;

        if ($refusal = $this->refuseStatusChange($previousStatus, $status)) {
            return $refusal;
        }

        $changes = array_intersect_key($validated, array_flip(['status', 'notes']));
        $changes['reviewed_by'] = $request->user()->id;
        $changes['reviewed_at'] = now();

        $similar = 0;
        DB::transaction(function () use ($event, $changes, $validated, &$similar) {
            // The other new events of the same type from the same IP (other windows of the same
            // activity) - before this one changes, so it is not counted (SE-15 of the admin).
            // Not for the closing of an attack: a new event cannot be closed without being
            // confirmed first (refuseStatusChange()).
            if (!empty($validated['apply_to_similar']) && ($changes['status'] ?? null) !== 'attack_closed') {
                $similar = $this->similarNew($event)->update($changes + ['updated_at' => now()]);
            }
            $event->update($changes);
        });

        $this->logAction(
            $request,
            CoreLog::class,
            'security_event_triaged',
            'Core',
            "Security event #{$event->id} ({$event->event_type}, IP: {$event->ip_address}) changed from status '{$previousStatus}' to '{$event->status}'."
                . ($similar ? " The same for {$similar} other new event(s) of the type from the IP." : ''),
            $event->id,
            'CoreSecurityEvent'
        );

        // Wrapper {data: ...} - DataHandler.put() unwraps it on the frontend.
        return $this->respond(new CoreSecurityEventResource($event->load(['user:id,full_name,user_email', 'reviewer:id,full_name'])), 200, ['applied_to_similar' => $similar]);
    }

    /**
     * @description Refusal of a state change that would take an attack out of the evidence (SE-02):
     *   a confirmed attack only goes on to `attack_closed`, a closed attack keeps its state, and
     *   only a confirmed attack can be closed.
     * @param string $from Stored state.
     * @param string $to Requested state.
     * @return JsonResponse|null 422, null = allowed.
     */
    private function refuseStatusChange(string $from, string $to): ?JsonResponse
    {
        if ($from === $to) {
            return null;
        }
        if (in_array($from, ['confirmed_attack', 'attack_closed'], true) && !($from === 'confirmed_attack' && $to === 'attack_closed')) {
            return response()->json([
                'message' => 'A confirmed attack is evidence - it can only be closed, and a closed attack keeps its state.',
                'error_code' => 'ATTACK_STATUS_LOCKED',
            ], 422);
        }
        if ($to === 'attack_closed' && $from !== 'confirmed_attack') {
            return response()->json([
                'message' => 'Only a confirmed attack can be closed.',
                'error_code' => 'ATTACK_NOT_CONFIRMED',
            ], 422);
        }

        return null;
    }

    /**
     * @description The other NEW events of the same type from the same IP address as the event.
     * @param CoreSecurityEvent $event
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function similarNew(CoreSecurityEvent $event)
    {
        return CoreSecurityEvent::query()
            ->whereKeyNot($event->id)
            ->where('status', 'new')
            ->where('event_type', $event->event_type)
            ->where(fn ($q) => $event->ip_address === null ? $q->whereNull('ip_address') : $q->where('ip_address', $event->ip_address));
    }

    /**
     * @description Permanently deletes a single record (false detection, or GDPR request for deletion
     * of a specific IP from logs) - only a reviewed event or a false positive (2026-11-29).
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $event = CoreSecurityEvent::findOrFail($id);

        // A new event has not been looked at, a confirmed / closed attack is evidence (SE-04).
        if (!in_array($event->status, CoreSecurityEvent::DELETABLE_STATUSES, true)) {
            return response()->json([
                'message' => 'Only a reviewed event or a false positive can be deleted - a new event has to be evaluated first and an attack stays as evidence.',
                'error_code' => 'EVENT_NOT_DELETABLE',
            ], 422);
        }
        $eventType = $event->event_type;
        $ip = $event->ip_address;

        $event->delete();

        $this->logAction(
            $request,
            CoreLog::class,
            'security_event_deleted',
            'Core',
            "Security event #{$id} ({$eventType}, IP: {$ip}) was manually deleted.",
            $id,
            'CoreSecurityEvent'
        );

        return response()->json(['message' => 'Record was deleted.']);
    }

    /**
     * @description Immediate manual purge of all records older than the currently set
     * retention (`core_security_settings.retention_days`). Same logic (and same cutoff
     * date - `now() - retention_days`) as scheduled daily cleanup
     * (PurgeSecurityEventsCommand, see routes/console.php) - here runnable on
     * demand from the UI via the "Clear old records" button. Confirmed attacks stay, a closed attack
     * counts from its closing (CoreSecurityEvent::scopeExpired()).
     */
    public function purge(Request $request): JsonResponse
    {
        $retentionDays = CoreSecuritySetting::current()->retention_days;
        $cutoff = Carbon::now()->subDays($retentionDays);

        $deleted = CoreSecurityEvent::expired($cutoff)->delete();
        // Samples of requests have their own, shorter period (issue #84).
        CoreSecurityEvent::expirePayloads();

        $this->logAction(
            $request,
            CoreLog::class,
            'security_events_purged',
            'Core',
            "Manual cleanup of security monitoring: deleted {$deleted} records older than {$retentionDays} days.",
            null,
            'CoreSecurityEvent'
        );

        return $this->respond([
            'deleted' => $deleted,
        ], 200, [], "Deleted {$deleted} records older than {$retentionDays} days.");
    }

    /**
     * @description Aggregated data for request/event volume chart in admin - counts
     * grouped by day for the last `$days` days (default 14), broken down by severity.
     * Sums `occurrences`, not row count - thanks to bucketing there are few rows, but `occurrences`
     * corresponds to the actual volume of suspicious requests.
     * @note The days are the days of the person (X-Timezone, issue #86) - the database keeps UTC, so
     *   the rows are summed by quarters of an hour of UTC in SQL and the quarters put into the local
     *   days here (every zone of the world is a whole quarter from UTC - India +5:30, Nepal +5:45;
     *   audit 2026-12-03 U12).
     * @return JsonResponse [{ day: "Y-m-d", severity, total: int }] by day.
     */
    public function stats(Request $request): JsonResponse
    {
        $days = max(1, min(self::MAX_STATS_DAYS, (int) $request->input('days', 14)));
        $zone = AppTime::zone($request);
        $from = Carbon::now($zone)->subDays($days)->startOfDay()->utc();
        $quarter = DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m-%d %H:', last_seen_at) || printf('%02d', (CAST(strftime('%M', last_seen_at) AS INTEGER) / 15) * 15) || ':00'"
            : "CONCAT(DATE_FORMAT(last_seen_at, '%Y-%m-%d %H:'), LPAD(FLOOR(MINUTE(last_seen_at) / 15) * 15, 2, '0'), ':00')";

        $totals = [];
        CoreSecurityEvent::query()
            // CAST to UNSIGNED - MySQL/PDO without explicit conversion often returns the result of
            // SUM() as a string, not an integer. Frontend then does `0 + "127"`, which in JS is
            // string concatenation ("0127"), not addition - see fix in
            // security-events.component.ts (buildChartDays) for defense on the other side as well.
            ->selectRaw("{$quarter} as quarter, severity, CAST(SUM(occurrences) AS UNSIGNED) as total")
            ->where('last_seen_at', '>=', $from)
            ->groupBy('quarter', 'severity')
            ->get()
            ->each(function ($row) use (&$totals, $zone) {
                $day = Carbon::parse((string) $row->quarter, 'UTC')->setTimezone($zone)->toDateString();
                $key = $day . '|' . $row->severity;
                $totals[$key] = ['day' => $day, 'severity' => $row->severity, 'total' => ($totals[$key]['total'] ?? 0) + (int) $row->total];
            });
        ksort($totals);

        return $this->respond(array_values($totals));
    }
}
