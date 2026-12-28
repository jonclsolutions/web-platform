<?php
/**
 * @file ProjectResource.php
 * @path app/Apps/Helpdesk/Http/Resources/ProjectResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A project of the Helpdesk for the administration. The support code only for those who
 *   manage the projects; the key never (it is shown once by the answer that made it).
 * @dependencies HelpdeskProject, WithAuthorship, AccountAuthority.
 */

namespace App\Apps\Helpdesk\Http\Resources;

use App\Apps\Helpdesk\Models\HelpdeskContact;
use App\Apps\Helpdesk\Models\HelpdeskProject;
use App\Http\Resources\Concerns\WithAuthorship;
use App\Models\User;
use App\Support\Auth\AccountAuthority;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HelpdeskProject
 */
class ProjectResource extends JsonResource
{
    use WithAuthorship;

    /** @description Permission that sees the support code. */
    public const MANAGE_PERMISSION = 'helpdesk-projects-manage';

    /**
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'public_id' => $this->public_id,
            'name' => $this->name,
            'client' => $this->client,
            'type' => $this->type,
            'domain' => $this->domain,
            'note' => $this->note,
            'status' => $this->is_closed ? 'closed' : 'open',
            'is_closed' => $this->is_closed,
            'closed_at' => AppTime::api($this->closed_at),
            'connection' => $this->secret_changed_at === null ? 'code' : 'button',
            'key_changed_at' => AppTime::api($this->secret_changed_at),
            'key_used_at' => AppTime::api($this->secret_used_at),
            'support_code' => $this->when(self::mayManage($request), fn () => $this->support_code),
            'support_code_changed_at' => AppTime::api($this->support_code_changed_at),
            'contacts_count' => $this->whenCounted('contacts'),
            'contacts' => $this->whenLoaded('contacts', fn () => $this->contacts
                ->map(fn (HelpdeskContact $contact) => ['name' => $contact->name, 'email' => $contact->email])->all()),
            'created_at' => AppTime::api($this->created_at),
            'updated_at' => AppTime::api($this->updated_at),
        ] + $this->authorshipFields($request);
    }

    /** @description Whether the signed-in account manages the projects. */
    private static function mayManage(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && (AccountAuthority::isSysadmin($user) || in_array(self::MANAGE_PERMISSION, $user->permissions, true));
    }
}
