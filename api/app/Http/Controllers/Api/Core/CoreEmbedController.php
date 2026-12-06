<?php
/**
 * @file CoreEmbedController.php
 * @path app/Http/Controllers/Api/Core/CoreEmbedController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Embedded parts of the public pages (EmbedRegistry): the admin of a host application
 *   (e.g. Texty webu → Vložené prvky) lists its pages, the parts the other applications offer and
 *   their placements and saves the whole list at once; the public pages of the host read what to
 *   show at their end. The permissions are those of the host (AppManifest::embedPermissions();
 *   the sysadmin always may).
 * @note Same site only for now - the public answer gives paths of the site (the page adds its
 *   language); no personal data.
 * @dependencies EmbedRegistry, CoreEmbedPlacement, AppRegistry (log of the host), LogsActivity
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Controller;
use App\Models\Core\CoreEmbedPlacement;
use App\Support\Apps\AppRegistry;
use App\Support\Embeds\EmbedRegistry;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CoreEmbedController extends Controller
{
    use LogsActivity;

    private const SYSADMIN_ROLE_NAME = 'sysadmin';

    /** @description Most placements of one host. */
    public const MAX_PLACEMENTS = 100;

    /**
     * @description The pages of the host, the offered parts (not its own) and the placements.
     * @param Request $request Signed-in admin.
     * @param string $module Host application id.
     * @return JsonResponse { pages: [{key, label_i18n}], items: [{key, app, label_i18n}], placements: [{page, embed}], can_update }
     */
    public function index(Request $request, string $module): JsonResponse
    {
        if ($refusal = $this->refuse($request, $module, 'view')) {
            return $refusal;
        }
        $pages = [];
        foreach (EmbedRegistry::pages($module) as $key => $label) {
            $pages[] = ['key' => (string) $key, 'label_i18n' => (array) $label];
        }
        $items = array_values(array_map(
            fn (array $item) => ['key' => $item['key'], 'app' => $item['app'], 'label_i18n' => $item['label_i18n']],
            array_filter(EmbedRegistry::items(), fn (array $item) => $item['app'] !== $module)
        ));

        return $this->respond([
            'pages' => $pages,
            'items' => $items,
            'placements' => EmbedRegistry::placements($module),
            'can_update' => $this->allowed($request, $module, 'update'),
        ]);
    }

    /**
     * @description Saves all placements of the host at once (their order = the order on a page).
     *   A placement of a part that is no longer offered may stay (it is not shown); a new one must
     *   be offered now.
     * @param Request $request { placements: [{page, embed}] }
     * @param string $module Host application id.
     * @return JsonResponse The stored placements; 422 a page / part unknown, twice, too many.
     */
    public function update(Request $request, string $module): JsonResponse
    {
        if ($refusal = $this->refuse($request, $module, 'update')) {
            return $refusal;
        }
        $pages = array_keys(EmbedRegistry::pages($module));
        $offered = array_keys(array_filter(EmbedRegistry::items(), fn (array $item) => $item['app'] !== $module));
        $stored = array_column(EmbedRegistry::placements($module), 'embed');
        $validator = Validator::make($request->all(), [
            'placements' => ['present', 'array', 'max:' . self::MAX_PLACEMENTS],
            'placements.*' => ['array:page,embed'],
            'placements.*.page' => ['required', 'string', 'in:' . implode(',', $pages)],
            'placements.*.embed' => ['required', 'string', 'regex:' . EmbedRegistry::KEY_PATTERN],
        ]);
        $validator->after(function ($validator) use ($request, $offered, $stored) {
            $seen = [];
            $perPage = [];
            foreach ((array) $request->input('placements', []) as $i => $placement) {
                $page = (string) ($placement['page'] ?? '');
                $embed = (string) ($placement['embed'] ?? '');
                if (!in_array($embed, $offered, true) && !in_array($embed, $stored, true)) {
                    $validator->errors()->add("placements.{$i}.embed", 'This part is not offered.');
                }
                if (isset($seen["{$page}|{$embed}"])) {
                    $validator->errors()->add("placements.{$i}.embed", 'The part is on this page already.');
                }
                $seen["{$page}|{$embed}"] = true;
                $perPage[$page] = ($perPage[$page] ?? 0) + 1;
                if ($perPage[$page] === EmbedRegistry::MAX_PER_PAGE + 1) {
                    $validator->errors()->add("placements.{$i}.page", 'Too many parts on this page.');
                }
            }
        });
        $data = $validator->validate();

        $order = [];
        DB::transaction(function () use ($module, $data, &$order) {
            CoreEmbedPlacement::query()->where('module', $module)->delete();
            foreach ($data['placements'] as $placement) {
                $sort = $order[$placement['page']] = ($order[$placement['page']] ?? -1) + 1;
                CoreEmbedPlacement::query()->create([
                    'module' => $module, 'page_key' => $placement['page'], 'embed_key' => $placement['embed'], 'sort_order' => $sort,
                ]);
            }
        });
        $this->logAction($request, AppRegistry::logModel($module), 'update', "Embeds:{$module}",
            'Embedded parts of the pages saved: ' . count($data['placements']), null, 'CoreEmbedPlacement');

        return $this->respond(['placements' => EmbedRegistry::placements($module)]);
    }

    /**
     * @description What the public pages of the host show at their end (parts offered now only).
     * @param string $module Host application id.
     * @return JsonResponse [{page, key, path, label_i18n}]; 404 when the application hosts nothing.
     */
    public function publicIndex(string $module): JsonResponse
    {
        if (EmbedRegistry::pages($module) === []) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        return $this->respond(EmbedRegistry::resolved($module));
    }

    /**
     * @description 404 for an application that hosts nothing, 403 (an update logged) without the permission.
     * @param Request $request Request.
     * @param string $module Host application id.
     * @param string $action `view` | `update`.
     * @return JsonResponse|null
     */
    private function refuse(Request $request, string $module, string $action): ?JsonResponse
    {
        if (AppRegistry::app($module)?->embedPermissions() === null || EmbedRegistry::pages($module) === []) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        if ($this->allowed($request, $module, $action)) {
            return null;
        }
        if ($action === 'update') {
            $this->logAction($request, AppRegistry::logModel($module), 'update_denied', "Embeds:{$module}",
                "Denied change of the embedded parts of {$module} (missing permission).", null, 'CoreEmbedPlacement');
        }

        return response()->json(['message' => 'You do not have permission to manage the embedded parts of this application.'], 403);
    }

    /**
     * @description The admin may view (view or update) / update (update) the placements of the host.
     * @param Request $request Request.
     * @param string $module Host application id.
     * @param string $action `view` | `update`.
     * @return bool
     */
    private function allowed(Request $request, string $module, string $action): bool
    {
        $user = $request->user();
        if (!$user) {
            return false;
        }
        if ($user->roles()->where('role_name', self::SYSADMIN_ROLE_NAME)->exists()) {
            return true;
        }
        $permissions = AppRegistry::app($module)?->embedPermissions() ?? [];
        $granted = (array) ($user->permissions ?? []);
        $needed = $action === 'view' ? [$permissions['view'] ?? null, $permissions['update'] ?? null] : [$permissions['update'] ?? null];

        return count(array_intersect(array_filter($needed), $granted)) > 0;
    }
}
