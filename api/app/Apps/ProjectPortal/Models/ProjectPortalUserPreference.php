<?php
/**
 * @file ProjectPortalUserPreference.php
 * @path app/Apps/ProjectPortal/Models/ProjectPortalUserPreference.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mails about the clients' activity a user of the administration wants (audit of the
 *   public part 2026-11, VP-16) - each user decides for himself, for all projects:
 *   - `notify_client_messages`: a client opened a thread / wrote a message (ProjectThreadActivityMail);
 *   - `notify_approval_decisions`: a client decided an approval request.
 *   A user without a row gets everything (the behaviour before the switches existed). The in-app
 *   notifications (bell of the administration) are not affected.
 * @dependencies users (cascade on delete), ProjectNotifier (filters the recipients)
 */

namespace App\Apps\ProjectPortal\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class ProjectPortalUserPreference extends Model
{
    /** @description Database table of the model. */
    protected $table = 'project_portal_user_preferences';

    /** @description One row per user - the user id is the key. */
    protected $primaryKey = 'user_id';

    /** @var bool The key is the user id, not a sequence. */
    public $incrementing = false;

    /** @description The switches, all on by default. */
    public const SWITCHES = ['notify_client_messages', 'notify_approval_decisions'];

    protected $fillable = ['user_id', 'notify_client_messages', 'notify_approval_decisions'];

    protected $casts = [
        'notify_client_messages'    => 'boolean',
        'notify_approval_decisions' => 'boolean',
    ];

    /**
     * @description Preferences of a user - the stored row or a new one with everything on.
     * @param User $user User of the administration.
     * @return self
     */
    public static function forUser(User $user): self
    {
        return static::firstOrNew(['user_id' => $user->id], array_fill_keys(self::SWITCHES, true));
    }

    /**
     * @description Ids of the users (of a list) who switched an e-mail off.
     * @param array<int, int> $userIds Candidate recipients.
     * @param string $switch One of SWITCHES.
     * @return array<int, int>
     */
    public static function usersWithout(array $userIds, string $switch): array
    {
        if ($userIds === [] || !in_array($switch, self::SWITCHES, true)) {
            return [];
        }

        return static::whereIn('user_id', $userIds)->where($switch, false)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }
}
