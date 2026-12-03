<?php
/**
 * @file JsServersRecipient.php
 * @path app/Apps/JsServers/Models/JsServersRecipient.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A sysadmin who switched the e-mails of JS Servery on (js_servers_recipients) - the
 *   choice of the account itself (JS Servery → Nastavení, AlertSettingsController). Whether the
 *   account really gets them decides ServerAlerts::recipients() (role, activation, block, e-mail
 *   policy). Deleted with the account.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @dependencies User
 */

namespace App\Apps\JsServers\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasAuthorship;

/**
 * @property int $id
 * @property int $user_id The account.
 * @property \Illuminate\Support\Carbon|null $created_at When it was switched on.
 */
class JsServersRecipient extends Model
{
    use HasAuthorship;

    public const UPDATED_AT = null;

    protected $table = 'js_servers_recipients';

    protected $fillable = ['user_id'];

    protected $casts = [
        'user_id' => 'integer',
    ];
}
