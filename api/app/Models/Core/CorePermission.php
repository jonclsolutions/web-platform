<?php
/**
 * @file CorePermission.php
 * @path app/Models/Core/CorePermission.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Model representing system-wide permissions.
 */

namespace App\Models\Core;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @description Manages individual permissions that can be assigned to roles.
 *
 * @property int $id The unique identifier for the permission.
 * @property string $permission_key The unique slug/key for the permission.
 * @property string|null $description A description of what this permission allows.
 * @property string $module Logical grouping used for displaying permissions (web/shop/core).
 */
class CorePermission extends Model
{
    /**
     * @var array<int, string> Core permissions reaching personal data, accounts or security
     *   (marked on the role page; the applications add theirs - AppManifest::sensitivePermissions()).
     */
    public const SENSITIVE_KEYS = [
        'view-deleted',
        'core-logs-view',
        'core-logs-delete',
        'core-administrators-view',
        'core-administrators-create',
        'core-administrators-update',
        'core-security-view',
        'core-security-update',
    ];

    /**
     * @description Whether a permission reaches personal data, accounts, security or deletes
     *   records - the role page marks it so it is not granted by mistake.
     * @param string $key Permission key.
     * @param array<int, string> $appSensitive Sensitive keys of the applications.
     * @return bool
     */
    public static function isSensitive(string $key, array $appSensitive = []): bool
    {
        return str_ends_with($key, '-delete')
            || str_ends_with($key, '-set-maintenance-mode')
            || in_array($key, self::SENSITIVE_KEYS, true)
            || in_array($key, $appSensitive, true);
    }

    /**
     * @var bool Indicates if the model should be timestamped.
     */
    public $timestamps = false;

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    protected $fillable = [
        'permission_key',
        'description',
        'module',
    ];

    /**
     * Get the roles associated with this permission (pivot `core_role_permissions`, see
     * CoreRole::permissions()).
     *
     * @return BelongsToMany
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(
            CoreRole::class,
            'core_role_permissions',
            'permission_id',
            'role_id'
        );
    }
}
