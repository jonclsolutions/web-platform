<?php
/**
 * @file AuditLogController.php
 * @path app/Http/Controllers/Api/AuditLogController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shared read endpoints of every audit log (AuditLog: core_logs and the log of each
 * application) - list with filters, full-text search, safe sorting and optional pagination, and
 * detail. The tables have the same columns, so a log controller only names its model.
 * @note A log may hide rows from some accounts (scope()) - the list, exports, charts and the
 *   detail use the same narrowed query.
 * @note Read only: every row is written by the server itself (LogsActivity, the database log
 *   channel, LogDataExport) - the browser cannot write the audit log.
 * @note Limits (2026-11-30): a page has at most 100 rows - an export loads pages of up to
 *   EXPORT_PAGE_MAX rows (`export` parameter, LogDataExport logs it once); the list without pages
 *   (`no_pagination`) is cut to EXPORT_LIMIT rows (`meta.limited`). `%` and `_` typed into the
 *   text filters are plain characters; `date_from` / `date_to` filter the day of `created_at`
 *   (a day without a time = the whole day); "errors only" covers every error type (ERROR_EVENTS),
 *   the presets `auth` / `changes` the sign-in (AUTH_EVENTS) / data changes (changeEvents() of the
 *   log model - the shared ones and those of the application);
 *   the `conditions` of the filter builder (ListFilter, filterFields()).
 * @dependencies
 * - App\Traits\AppliesSafeSorting: whitelisted sort column / direction.
 * - Controller::respond() / respondPaginated(): the API envelope.
 * - AuditLog (the model of the log), AuditLogResource (one row), Like (escaped LIKE).
 */

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Core\AuditLogResource;
use App\Models\Core\AuditLog;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Time\AppTime;
use App\Traits\AppliesSafeSorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

abstract class AuditLogController extends Controller
{
    use AppliesSafeSorting;

    /** @description Most rows of a page of the list. */
    public const PER_PAGE_MAX = 100;

    /** @description Most rows of a page loaded by an export (the admin loads the pages one by one). */
    public const EXPORT_PAGE_MAX = 5000;

    /** @description Most rows of the list without pages (`no_pagination`). */
    public const EXPORT_LIMIT = 50000;

    /**
     * @description Model of the log table (e.g. CoreLog::class).
     * @return class-string<AuditLog>
     */
    abstract protected function model(): string;

    /**
     * @description API resource of one log row.
     * @return class-string<JsonResource>
     */
    protected function resource(): string
    {
        return AuditLogResource::class;
    }

    /**
     * @description Fields the log may be filtered by with the conditions of the filter builder
     *   (ListFilter) - the columns every log table has.
     * @return array<string, ListField>
     */
    protected function filterFields(): array
    {
        return [
            'id'          => ListField::number('id'),
            'event_type'  => ListField::choice('event_type'),
            'module'      => ListField::choice('module'),
            'user_plain'  => ListField::text('user_plain'),
            'origin'      => ListField::text('origin'),
            'description' => ListField::text('description'),
            'created_at'  => ListField::date('created_at'),
            // the rows of one request / job - the link from the history of a record (issue #82)
            'request_id'  => ListField::text('request_id'),
        ];
    }

    /**
     * @description Paginated list of audit events with optional filters.
     * @param Request $request Filters (id, event_type, module, user_plain, origin, date_from,
     *   date_to), `search`, `preset=errors` (only errors - the link of the page Applications),
     *   sorting, `per_page` (≤ 100, ≤ 5000 for an export) and `no_pagination` (≤ 50 000 rows).
     * @return JsonResponse
     * @note `search` is wrapped in its own `where(function ($q) { ... })`, so a future scope
     * condition cannot be bypassed by the OR; it narrows together with the column filters (AND).
     */
    public function index(Request $request): JsonResponse
    {
        $max = $request->filled('export') ? self::EXPORT_PAGE_MAX : self::PER_PAGE_MAX;
        $perPage = max(1, min((int) $request->input('per_page', 15), $max));
        $query = $this->model()::query();
        $this->scope($query, $request);

        // Exact match - the ID is numeric.
        if ($request->filled('id')) {
            $query->where('id', $request->input('id'));
        }

        // Presets: "errors" (the link of the page Applications - errors only), "auth" and
        // "changes" (the activity filters of a dashboard - sign-in / changes of data only).
        $preset = match ($request->input('preset')) {
            'errors'  => AuditLog::ERROR_EVENTS,
            'auth'    => AuditLog::AUTH_EVENTS,
            'changes' => $this->model()::changeEvents(),
            default   => null,
        };
        if ($preset !== null) {
            $query->whereIn('event_type', $preset);
        }

        if ($request->filled('event_type')) {
            $query->where('event_type', $request->event_type);
        }

        if ($request->filled('module')) {
            $query->where('module', $request->module);
        }

        // Partial match - users usually know only a part of the e-mail.
        if ($request->filled('user_plain')) {
            Like::contains($query, 'user_plain', (string) $request->input('user_plain'));
        }

        if ($request->filled('origin')) {
            Like::contains($query, 'origin', (string) $request->input('origin'));
        }

        // Day of the event (the date filters of the admin); a day without a time = the whole day.
        if ($request->filled('date_from')) {
            $query->where('created_at', '>=', $this->dayBound((string) $request->input('date_from'), false));
        }
        if ($request->filled('date_to')) {
            $query->where('created_at', $this->isDay((string) $request->input('date_to')) ? '<' : '<=', $this->dayBound((string) $request->input('date_to'), true));
        }

        if (is_string($search = $request->input('search')) && $search !== '') {
            $query->where(function ($q) use ($search) {
                foreach (['event_type', 'module', 'user_plain', 'origin', 'description'] as $column) {
                    Like::contains($q, $column, $search, 'or');
                }
            });
        }

        // Conditions of the filter builder (field · operator · value, ListFilter).
        ListFilter::apply($query, $request, $this->filterFields());

        $this->applySorting($query, $request, 'created_at', 'desc');
        // rows of the same second (one action writes several) in the order they were written -
        // the id follows the chosen direction (2026-12-03)
        [, $direction] = $this->resolveSorting($request, $query->getModel()->getTable(), 'created_at', 'desc');
        $query->orderBy($query->getModel()->getTable() . '.id', $direction);

        // admin charts and reports: only the chart columns and the date of the chosen period
        if ($this->isReportRequest($request)) {
            return $this->respondReport($request, $query, $this->resource(), ['event_type', 'module']);
        }

        if (filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN)) {
            // A whole log can have hundreds of thousands of rows - the admin exports a larger
            // one by pages; this list is cut and says so.
            $total = (clone $query)->count();
            $rows = $query->limit(self::EXPORT_LIMIT)->get();

            return $this->respond($this->resource()::collection($rows), 200, $total > self::EXPORT_LIMIT ? ['total' => $total, 'limited' => true] : []);
        }

        return $this->respondPaginated($query->paginate($perPage), $this->resource());
    }

    /**
     * @description Whether a filter value is a day alone ("YYYY-MM-DD").
     * @param string $value Filter value.
     * @return bool
     */
    private function isDay(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1;
    }

    /**
     * @description A date filter value as a UTC bound (the logs keep UTC, issue #86): a day alone is
     *   the day of the person (X-Timezone) - its start, or the start of the next day for the end
     *   (compared with `<`); a time is taken in the zone of the person; anything else as it is.
     * @param string $value `YYYY-MM-DD` or a date with a time.
     * @param bool $end The bound of the end of the period.
     * @return \Illuminate\Support\Carbon|string
     */
    private function dayBound(string $value, bool $end)
    {
        if ($this->isDay($value)) {
            return AppTime::dayRange($value)[$end ? 1 : 0];
        }
        try {
            return AppTime::parse($value) ?? $value;
        } catch (\Throwable) {
            return $value;
        }
    }

    /**
     * @description Detail of one audit event.
     * @param int|string $id
     * @return JsonResponse
     */
    public function show($id): JsonResponse
    {
        $resource = $this->resource();
        $query = $this->model()::query();
        $this->scope($query, request());

        return $this->respond(new $resource($query->findOrFail($id)));
    }

    /**
     * @description Rows the signed-in account may read - every row by default; a log narrows it
     *   (CoreLogController: the rows of the system status are for the sysadmin only). Applied to
     *   the list, its exports, charts and the detail alike.
     * @param Builder $query Query of the log.
     * @param Request $request The request (its user).
     * @return void
     */
    protected function scope(Builder $query, Request $request): void
    {
    }
}
