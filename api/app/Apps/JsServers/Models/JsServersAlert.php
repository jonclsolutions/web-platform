<?php
/**
 * @file JsServersAlert.php
 * @path app/Apps/JsServers/Models/JsServersAlert.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The alert state of one server (js_servers_alerts), written only by ServerAlerts:
 *   `open` - problem => the accounts its problem e-mail was delivered to; `resolved` - problem =>
 *   the accounts whose resolved e-mail is still to be delivered. A problem is the key of a failing
 *   check or ServerAlerts::SILENT. The name and the domain are a copy, so the resolved e-mail can
 *   name a deleted server. The row exists only while something is open or waiting.
 * @dependencies none (no foreign key - see the migration)
 */

namespace App\Apps\JsServers\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $server_id Id of the server (it may be deleted already).
 * @property string $name Name of the server (copy).
 * @property string $domain Domain of the server (copy).
 * @property array<string, array<int, int>> $open Open problems => accounts told.
 * @property array<string, array<int, int>> $resolved Fixed problems => accounts waiting for the resolved e-mail.
 */
class JsServersAlert extends Model
{
    protected $table = 'js_servers_alerts';

    protected $fillable = ['server_id', 'name', 'domain', 'open', 'resolved'];

    protected $casts = [
        'server_id' => 'integer',
        'open'      => 'array',
        'resolved'  => 'array',
    ];
}
