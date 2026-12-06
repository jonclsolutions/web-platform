<?php
/**
 * @file JsServersServer.php
 * @path app/Apps/JsServers/Models/JsServersServer.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A server of a client registered in JS Servery (js_servers_servers): its name and
 *   domain, the public id sent with every report (`report_id`), its own key (`secret`), whether it
 *   is blocked and the state of its last report.
 * @note The key: 32 random bytes as 64 hex characters, stored encrypted (cast `encrypted`, APP_KEY)
 *   - the central installation needs the key itself to check the HMAC of a report, a hash would not
 *   do. It is hidden (never in an answer, never in the audit log - ModelChanges leaves hidden
 *   attributes out) and shown only once: when the server is added and when a new key is made.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - its own history (RecordHistory).
 * @dependencies none
 */

namespace App\Apps\JsServers\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;

/**
 * @property int $id
 * @property string $name Name of the client / installation (max 120).
 * @property string $domain Domain of the installation, lower case (unique).
 * @property string $report_id Public id of the server (`srv_` + 24 hex), unique.
 * @property string $secret Key of the HMAC signature (64 hex), encrypted at rest, hidden.
 * @property \Illuminate\Support\Carbon|null $secret_rotated_at When the key was last replaced.
 * @property bool $is_blocked Reports of the server are refused.
 * @property \Illuminate\Support\Carbon|null $last_report_at Time of the last accepted report.
 * @property \Illuminate\Support\Carbon|null $first_report_at Time of the first accepted report.
 * @property \Illuminate\Support\Carbon|null $blocked_at Since when it is blocked (null = not blocked).
 * @property \Illuminate\Support\Carbon|null $refused_at Time of the last refused report (a known id).
 * @property string|null $refused_reason Why: time | blocked | signature | invalid | replay.
 * @property string|null $last_status ok | warn | fail of the last report.
 * @property string|null $last_version Version of the installation of the last report.
 * @property int $last_failed Failing checks of the last report.
 * @property int $last_warnings Warning checks of the last report.
 */
class JsServersServer extends Model
{
    use HasAuthorship, HasHistory;

    /** @description Attributes the application changes by itself - no author / history change (issue #82). */
    public const UNTRACKED_ATTRIBUTES = ['last_report_at', 'first_report_at', 'last_status', 'last_version', 'last_failed', 'last_warnings', 'refused_at', 'refused_reason'];

    /** @description Prefix of the public id. */
    public const REPORT_ID_PREFIX = 'srv_';

    /** @description A public id: the prefix and 24 lower-case hex characters. */
    public const REPORT_ID_PATTERN = '/^srv_[0-9a-f]{24}$/';

    protected $table = 'js_servers_servers';

    protected $fillable = ['name', 'domain', 'note'];

    protected $hidden = ['secret'];

    protected $casts = [
        'secret'            => 'encrypted',
        'secret_rotated_at' => 'datetime',
        'is_blocked'        => 'boolean',
        'last_report_at'    => 'datetime',
        'first_report_at'   => 'datetime',
        'blocked_at'        => 'datetime',
        'refused_at'        => 'datetime',
        'last_failed'       => 'integer',
        'last_warnings'     => 'integer',
    ];

    /** @description States of a server in the overview (state()). */
    public const STATE_BLOCKED = 'blocked';
    public const STATE_NEVER = 'never';
    public const STATE_SILENT = 'silent';

    /**
     * @description The state of the server in the overview: blocked; never reported; silent (the
     *   last report older than `js-servers.silent_after_minutes`); else the state of its last
     *   report (ok / warn / fail).
     * @return string blocked | never | silent | ok | warn | fail
     */
    public function state(): string
    {
        if ($this->is_blocked) {
            return self::STATE_BLOCKED;
        }
        if ($this->last_report_at === null) {
            return self::STATE_NEVER;
        }
        if ($this->last_report_at->lt(now()->subMinutes((int) config('js-servers.silent_after_minutes', 30)))) {
            return self::STATE_SILENT;
        }

        return in_array($this->last_status, ['ok', 'warn', 'fail'], true) ? (string) $this->last_status : 'ok';
    }

    /**
     * @description A new key: 32 random bytes as 64 hex characters.
     * @return string
     */
    public static function newSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * @description A new public id (see REPORT_ID_PATTERN) not used by another server.
     * @return string
     */
    public static function newReportId(): string
    {
        do {
            $id = self::REPORT_ID_PREFIX . bin2hex(random_bytes(12));
        } while (self::query()->where('report_id', $id)->exists());

        return $id;
    }
}
