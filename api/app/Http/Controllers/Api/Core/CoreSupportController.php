<?php
/**
 * @file CoreSupportController.php
 * @path app/Http/Controllers/Api/Core/CoreSupportController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "Nahlásit chybu" of the administration (core/support): whether it is connected, the
 *   address for a click, and the settings - storing / removing the key of the support and its test.
 * @security The key goes only in: no answer and no log row has it.
 * @dependencies SupportLink, CoreSupportSetting, LogsActivity.
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Controller;
use App\Models\Core\CoreLog;
use App\Models\Core\CoreSupportSetting;
use App\Support\Support\SupportLink;
use App\Support\Time\AppTime;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CoreSupportController extends Controller
{
    use LogsActivity;

    /**
     * @description Whether the button is shown (a key is stored).
     * @return JsonResponse { available }
     */
    public function state(): JsonResponse
    {
        return $this->respond(['available' => SupportLink::configured()]);
    }

    /**
     * @description The address for a click: with the project, the person and the page filled in, or the
     *   plain page when the link cannot be had.
     * @param Request $request { page: path of the administration, lang }
     * @return JsonResponse { url, is_direct }
     */
    public function link(Request $request): JsonResponse
    {
        $data = $request->validate(['page' => ['nullable', 'string', 'max:300', 'regex:/^\/[^\p{C}]*$/u'], 'lang' => ['nullable', 'string', 'max:8']]);
        $user = $request->user();

        return $this->respond(SupportLink::open([
            'email' => (string) $user->user_email,
            'name' => (string) ($user->full_name ?: $user->user_email),
            'page' => $data['page'] ?? null,
            'lang' => $data['lang'] ?? null,
        ]));
    }

    /**
     * @description The settings - never the key itself.
     * @return JsonResponse { has_key, key_changed_at }
     */
    public function show(): JsonResponse
    {
        $setting = CoreSupportSetting::current();

        return $this->respond(['has_key' => $setting->secret_changed_at !== null, 'key_changed_at' => AppTime::api($setting->secret_changed_at)]);
    }

    /**
     * @description Stores a new key, or removes it (null) - the button disappears.
     * @param Request $request { key }
     * @return JsonResponse The same as show(); 422 for a key of another form.
     */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['present', 'nullable', 'string', 'max:120', 'regex:' . SupportLink::KEY_PATTERN]]);
        $key = $data['key'] ?? null;
        $setting = CoreSupportSetting::current();
        $setting->fill(['secret' => $key, 'secret_changed_at' => $key === null ? null : now()])->save();
        $this->logAction($request, CoreLog::class, $key === null ? 'support_key_removed' : 'support_key_changed', 'Core',
            $key === null ? 'The key of the support was removed.' : 'The key of the support was changed.', $setting->id, 'CoreSupportSetting', ['key']);

        return $this->show();
    }

    /**
     * @description Tries the stored key.
     * @return JsonResponse { result: ok | refused | unreachable | no_key, project }
     */
    public function test(): JsonResponse
    {
        return $this->respond(SupportLink::test());
    }
}
