<?php
/**
 * @file ProjectAccountResource.php
 * @path app/Apps/ProjectPortal/Http/Resources/ProjectAccountResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Client account of the portal for the administration (never the password hash).
 *   `active_sessions` = devices currently signed in (when counted).
 * @dependencies App\Apps\ProjectPortal\Models\ProjectAccount
 */

namespace App\Apps\ProjectPortal\Http\Resources;

use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProjectAccountResource extends JsonResource
{
    /**
     * @description Fields of the account.
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'username'        => $this->username,
            'display_name'    => $this->display_name,
            'email'           => $this->email,
            // Chosen by the client in the portal (read-only for the administration).
            'notify_replies'           => (bool) $this->notify_replies,
            'notify_checkpoint_status' => (bool) $this->notify_checkpoint_status,
            'notify_checkpoint_dates'  => (bool) $this->notify_checkpoint_dates,
            'language'        => $this->language,
            'notify_updates'           => (bool) $this->notify_updates,
            'notify_approvals'         => (bool) $this->notify_approvals,
            'has_password'      => !empty($this->password_hash),
            'email_verified_at' => AppTime::api($this->email_verified_at),
            'invited_at'        => AppTime::api($this->invited_at),
            'password_set_at' => AppTime::api($this->password_set_at),
            'last_login_at'   => AppTime::api($this->last_login_at),
            'active_sessions' => $this->when(isset($this->active_sessions_count), fn () => (int) $this->active_sessions_count),
            'created_at'      => AppTime::api($this->created_at),
        ];
    }
}
