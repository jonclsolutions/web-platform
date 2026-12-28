<?php
/**
 * @file HelpdeskRecipient.php
 * @path app/Apps/Helpdesk/Models/HelpdeskRecipient.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description An account that wants e-mails about the reports - each user switches it on for himself,
 *   off by default; removed with the account (foreign key).
 * @dependencies none.
 */

namespace App\Apps\Helpdesk\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 */
class HelpdeskRecipient extends Model
{
    protected $table = 'helpdesk_recipients';

    protected $fillable = ['user_id'];
}
