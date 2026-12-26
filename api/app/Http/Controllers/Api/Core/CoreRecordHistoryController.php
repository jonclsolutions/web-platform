<?php
/**
 * @file CoreRecordHistoryController.php
 * @path app/Http/Controllers/Api/Core/CoreRecordHistoryController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The history of one record (issue #82) - `GET core/record-history/{type}/{id}`:
 *   the entries of the record and of its parts, newest first, by pages. One endpoint for every
 *   history type of the core and the applications (RecordHistory::types()).
 * @security Read under the same rule as the detail of the record (decision of the owner): the
 *   permission of its type (any of `a|b`, the sysadmin always; a type without one = only the
 *   sysadmin), an account its own history (`self`), the limit of the readable records of the type
 *   (`scope`, e.g. own links). A record one may not read answers 404 like its detail - an unknown
 *   type, a part of a record (no history of its own) and a missing record too. A refused
 *   permission is a security event like a refused route (CheckPermission). Only an account of the
 *   administration - never a client of a portal or a shop. A field the detail shows only to some
 *   (HistoryType::$restricted, e.g. the note about an account) is only "changed" for the others.
 * @dependencies RecordHistory, HistoryType, CoreRecordHistory, CoreRecordHistoryResource,
 *   AccountAuthority, CoreSecurityEvent.
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Controller;
use App\Http\Resources\Core\CoreRecordHistoryResource;
use App\Models\Core\CoreLog;
use App\Models\Core\CoreRecordHistory;
use App\Models\Core\CoreSecurityEvent;
use App\Models\User;
use App\Support\Apps\AppRegistry;
use App\Support\Auth\AccountAuthority;
use App\Support\History\HistoryType;
use App\Support\History\RecordHistory;
use App\Support\Http\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CoreRecordHistoryController extends Controller
{
    /** @description Entries per page by default / at most. */
    private const PER_PAGE = 50;
    private const PER_PAGE_MAX = 100;

    /**
     * @description The history of a record.
     * @param Request $request `page`, `per_page` (≤ 100).
     * @param string $type History type (e.g. `shop_order`).
     * @param string $id Id of the record.
     * @return JsonResponse `{data: [entry…], meta: {total, per_page, current_page, last_page, type,
     *   log_app}}`; 403 no permission / not an admin; 404 unknown type, a part, a missing or
     *   unreadable record.
     */
    public function index(Request $request, string $type, string $id): JsonResponse
    {
        $user = $request->user();
        if (!$user instanceof User) {
            return response()->json(['message' => 'Insufficient permissions.'], 403);
        }
        $definition = RecordHistory::types()[$type] ?? null;
        if ($definition === null || !$definition->record || !ctype_digit($id)) {
            return response()->json(['message' => 'Record not found.'], 404);
        }
        if (!$this->mayRead($user, $definition, (int) $id)) {
            CoreSecurityEvent::record(
                'permission_denied',
                'warning',
                $request->ip(),
                CoreSecurityEvent::contextFromRequest($request, ['required_permission' => $definition->permission ?? 'sysadmin'])
            );

            return response()->json(['message' => 'Insufficient permissions.'], 403);
        }
        if (!$this->exists($definition, (int) $id, $request)) {
            return response()->json(['message' => 'Record not found.'], 404);
        }

        $page = CoreRecordHistory::query()
            ->where(fn ($q) => $q->where('record_type', $type)->where('record_id', (int) $id)->whereNull('parent_type'))
            ->orWhere(fn ($q) => $q->where('parent_type', $type)->where('parent_id', (int) $id))
            ->orderByDesc('id')
            ->paginate(PerPage::of($request, self::PER_PAGE, self::PER_PAGE_MAX));

        $request->attributes->set('record_history_batches', $this->batchSizes($page->items()));
        $request->attributes->set('record_history_logged', $this->loggedRequests($page->items(), RecordHistory::appOf($type)));
        $request->attributes->set('record_history_hidden_fields', $this->hiddenFields($user));

        return $this->respondPaginated($page, CoreRecordHistoryResource::class, [
            'type'    => $type,
            // the application whose audit log has the rows of the entries (the link by request_id)
            'log_app' => RecordHistory::appOf($type),
        ]);
    }

    /**
     * @description May the account read the history of a record of the type?
     * @param User $user Signed-in admin.
     * @param HistoryType $definition The type.
     * @param int $id Id of the record.
     * @return bool
     */
    private function mayRead(User $user, HistoryType $definition, int $id): bool
    {
        if (AccountAuthority::isSysadmin($user) || ($definition->self && $id === (int) $user->id)) {
            return true;
        }

        return $definition->permission !== null
            && array_intersect(explode('|', $definition->permission), $user->permissions ?? []) !== [];
    }

    /**
     * @description Fields whose values the account may not read (HistoryType::$restricted), of the records and of their parts.
     * @param User $user Signed-in admin.
     * @return array<string, array<int, string>> Type => fields.
     */
    private function hiddenFields(User $user): array
    {
        if (AccountAuthority::isSysadmin($user)) {
            return [];
        }
        $permissions = $user->permissions ?? [];

        return array_map(fn (HistoryType $type) => array_keys(array_filter($type->restricted, fn (string $permission) => !in_array($permission, $permissions, true))), RecordHistory::types());
    }

    /**
     * @description Does the record exist (also in the trash) within the readable records?
     * @param HistoryType $definition The type.
     * @param int $id Id of the record.
     * @param Request $request Current request (scope of the type).
     * @return bool
     */
    private function exists(HistoryType $definition, int $id, Request $request): bool
    {
        $query = $definition->model::query();
        if (method_exists($definition->model, 'bootSoftDeletes')) {
            $query->withTrashed();
        }
        if ($definition->scope !== null) {
            ($definition->scope)($query, $request);
        }

        return $query->whereKey($id)->exists();
    }

    /**
     * @description Requests of the page that wrote a row into the audit log of the record's
     *   application - only their entries link the log (a queued job, the scheduler or the public
     *   often write none; audit 2026-12-03 #2).
     * @param array<int, CoreRecordHistory> $entries Entries of the page.
     * @param string|null $app `core` or the id of the application.
     * @return array<int, string> Request ids with a log row.
     */
    private function loggedRequests(array $entries, ?string $app): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($entry) => $entry->request_id, $entries))));
        $log = $app === 'core' ? CoreLog::class : ($app !== null ? AppRegistry::app($app)?->logModel() : null);
        if ($ids === [] || $log === null) {
            return [];
        }

        return $log::query()->whereIn('request_id', $ids)->distinct()->pluck('request_id')->all();
    }

    /**
     * @description How many records of the same kind each request of the page changed - an entry
     *   of a bulk action says it was one of n (records of another kind changed along, e.g. the
     *   stock of the products of a cancelled order, do not count - audit 2026-12-03 #3).
     * @param array<int, CoreRecordHistory> $entries Entries of the page.
     * @return array<string, int> `request id|type` => number of records (only above 1)
     */
    private function batchSizes(array $entries): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($entry) => $entry->request_id, $entries))));
        if ($ids === []) {
            return [];
        }
        $sizes = [];
        $rows = CoreRecordHistory::query()
            ->whereIn('request_id', $ids)
            ->whereNull('parent_type')
            ->select('request_id', 'record_type', 'record_id')
            ->distinct()
            ->get();
        foreach ($rows as $row) {
            $key = "{$row->request_id}|{$row->record_type}";
            $sizes[$key] = ($sizes[$key] ?? 0) + 1;
        }

        return array_filter($sizes, fn (int $size) => $size > 1);
    }
}
