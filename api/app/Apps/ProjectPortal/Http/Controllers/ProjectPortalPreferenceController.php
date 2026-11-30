<?php
/**
 * @file ProjectPortalPreferenceController.php
 * @path app/Apps/ProjectPortal/Http/Controllers/ProjectPortalPreferenceController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mails about the clients' activity of the signed-in user of the administration
 *   (audit of the public part 2026-11, VP-16): a user who answers clients of many projects
 *   switches off the e-mails about new client messages and / or approval decisions for himself -
 *   for every project at once. Only his own switches; the in-app notifications stay.
 *   GET / PUT project-portal/my-notifications (permission of the people who get these e-mails,
 *   Project::ASSIGNEE_PERMISSION).
 * @dependencies ProjectPortalUserPreference, LogsActivity
 */

namespace App\Apps\ProjectPortal\Http\Controllers;

use App\Apps\ProjectPortal\Models\ProjectPortalLog;
use App\Apps\ProjectPortal\Models\ProjectPortalUserPreference;
use App\Http\Controllers\Controller;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProjectPortalPreferenceController extends Controller
{
    use LogsActivity;

    /**
     * @description The switches of the signed-in user (a user without a row has all on).
     * @param Request $request
     * @return JsonResponse {notify_client_messages, notify_approval_decisions}
     */
    public function show(Request $request): JsonResponse
    {
        return $this->respond($this->switches(ProjectPortalUserPreference::forUser($request->user())));
    }

    /**
     * @description Saves the switches sent (the others stay); the log names the changed ones.
     * @param Request $request {notify_client_messages?, notify_approval_decisions?} booleans
     * @return JsonResponse The switches after the change.
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate(array_fill_keys(ProjectPortalUserPreference::SWITCHES, ['sometimes', 'boolean']));
        $preference = ProjectPortalUserPreference::forUser($request->user());
        $before = $this->switches($preference);
        $preference->fill($validated);
        $changed = array_keys(array_diff_assoc($this->switches($preference), $before));
        $preference->save();

        if ($changed !== []) {
            $states = array_map(fn (string $column) => $column . ' ' . ($preference->{$column} ? 'on' : 'off'), $changed);
            $this->logAction($request, ProjectPortalLog::class, 'team_email_preferences', 'ProjectPortal',
                'E-mails about the clients\' activity: ' . implode(', ', $states));
        }

        return $this->respond($this->switches($preference));
    }

    /**
     * @description The switches as booleans.
     * @param ProjectPortalUserPreference $preference
     * @return array<string, bool>
     */
    private function switches(ProjectPortalUserPreference $preference): array
    {
        $out = [];
        foreach (ProjectPortalUserPreference::SWITCHES as $column) {
            $out[$column] = (bool) ($preference->{$column} ?? true);
        }

        return $out;
    }
}
