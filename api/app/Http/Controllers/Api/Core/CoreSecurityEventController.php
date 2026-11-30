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
 * @dependencies CoreSecurityEvent (scopes expired / awaitingTriage), CoreSecurityEventResource.
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\Core\CoreSecurityEvent\UpdateCoreSecurityEventRequest;
use App\Http\Resources\Core\CoreSecurityEventResource;
use App\Models\Core\CoreLog;
use App\Models\Core\CoreSecurityEvent;
use App\Models\Core\CoreSecuritySetting;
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
        $event = CoreSecurityEvent::with(['user:id,full_name,user_email', 'reviewer:id,full_name'])->findOrFail($id);

        return $this->respond(new CoreSecurityEventResource($event), 200, [
            // other new events of the same type from the same IP (the triage can evaluate them too)
            'similar_new_count' => $this->similarNew($event)->count(),
        ]);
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
     */
    public function stats(Request $request): JsonResponse
    {
        $days = max(1, min(self::MAX_STATS_DAYS, (int) $request->input('days', 14)));
        $from = Carbon::now()->subDays($days)->startOfDay();

        $rows = CoreSecurityEvent::query()
            // CAST to UNSIGNED - MySQL/PDO without explicit conversion often returns the result of
            // SUM() as a string, not an integer. Frontend then does `0 + "127"`, which in JS is
            // string concatenation ("0127"), not addition - see fix in
            // security-events.component.ts (buildChartDays) for defense on the other side as well.
            ->selectRaw('DATE(last_seen_at) as day, severity, CAST(SUM(occurrences) AS UNSIGNED) as total')
            ->where('last_seen_at', '>=', $from)
            ->groupBy('day', 'severity')
            ->orderBy('day')
            ->get();

        return $this->respond($rows);
    }
}