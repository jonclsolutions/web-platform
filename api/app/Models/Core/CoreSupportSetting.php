<?php
/**
 * @file CoreSupportSetting.php
 * @path app/Models/Core/CoreSupportSetting.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Key of the button "Nahlásit chybu" (one row). Stored encrypted, never sent to a
 *   browser nor written into a log.
 * @dependencies HasAuthorship.
 */

namespace App\Models\Core;

use App\Models\Concerns\HasAuthorship;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int         $id
 * @property string|null $secret             <id>_<64 hex> as the support gave it; null = no button
 * @property Carbon|null $secret_changed_at
 */
class CoreSupportSetting extends Model
{
    use HasAuthorship;

    protected $table = 'core_support_settings';

    protected $fillable = ['secret', 'secret_changed_at'];

    protected $hidden = ['secret'];

    protected $casts = ['secret' => 'encrypted', 'secret_changed_at' => 'datetime'];

    /**
     * @description The row (new and not saved when there is none).
     * @return self
     */
    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? new self();
    }
}
