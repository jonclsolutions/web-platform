<?php
/**
 * @file UserPreferenceController.php
 * @path app/Http/Controllers/Api/UserPreferenceController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Display preferences of the signed-in account (My account → Preferences) - today the
 *   colour mode of the administration (`ui_theme`: light / dark, App\Support\Ui\UiTheme). Always the
 *   OWN account (no id in the address - nobody sets it for another account) and no permission: every
 *   signed-in account chooses its own look. The session answers (login, refresh, /user) bring the
 *   stored value, so the choice follows the account to every browser.
 * @note Not written to the audit log - a display preference changes no data and no access.
 * @dependencies App\Support\Ui\UiTheme, App\Models\User
 */

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Ui\UiTheme;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserPreferenceController extends Controller
{
    /**
     * @description Saves the colour mode of the own account.
     * @param Request $request `ui_theme` (light | dark).
     * @return JsonResponse 200 {data: {ui_theme}}; 422 for another value.
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ui_theme' => ['required', 'string', Rule::in(UiTheme::VALUES)],
        ]);

        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['ui_theme' => $validated['ui_theme']])->save();

        return $this->respond(['ui_theme' => UiTheme::of($user->ui_theme)]);
    }
}
