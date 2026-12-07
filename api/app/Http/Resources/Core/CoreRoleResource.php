<?php
/**
 * @file CoreRoleResource.php
 * @path app/Http/Resources/Core/CoreRoleResource.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Resource transformation for system roles.
 * @note The author of the record for the admin (issue #82): WithAuthorship.
 */

namespace App\Http\Resources\Core;

use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

class CoreRoleResource extends JsonResource
{
    use WithAuthorship;

    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'role_name'     => $this->role_name,
            'description'   => $this->description,
            'is_protected'  => $this->isProtected(),
            'forces_2fa'    => (bool) $this->forces_2fa,
            'users_count'   => $this->users_count ?? $this->users()->count(),
            'permissions'   => $this->whenLoaded(
                'permissions',
                fn () => $this->permissions->pluck('permission_key')->values(),
                []
            ),
            'created_at'    => AppTime::api($this->created_at),
            'updated_at'    => AppTime::api($this->updated_at),
        ] + $this->authorshipFields($request);
    }
}
