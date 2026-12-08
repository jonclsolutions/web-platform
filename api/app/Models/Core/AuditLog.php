<?php
/**
 * @file AuditLog.php
 * @path app/Models/Core/AuditLog.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Base of every audit log table (core_logs and the log of each application). The
 *   tables have the same columns, so the core writes them with one trait (LogsActivity), reads
 *   them with one controller (AuditLogController) and one resource (AuditLogResource); a log of an
 *   application is a subclass naming only its table.
 * @usage `final class ShopLog extends AuditLog { protected $table = 'shop_logs'; }`
 * @dependencies User (author of the event).
 */

namespace App\Models\Core;

use App\Support\Audit\Actor;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string|null $origin IP address / origin of the request.
 * @property string $event_type
 * @property string $module
 * @property string|null $description
 * @property array|null $context_data Event details.
 * @property string|null $request_id Id of the request / queued job that wrote the row (issue #82).
 * @property \Illuminate\Support\Carbon|null $created_at
 */
abstract class AuditLog extends Model
{
    /** @description Event type of an error (a failed e-mail, payment, import…) - counted by the status of the applications. */
    public const EVENT_ERROR = 'error';

    /**
     * @description Every event type of an error: a handled error of an action (`error`) and the
     *   serious records of the application log (DatabaseLogHandler: an unhandled exception = HTTP
     *   500, a failed job / e-mail) - the "errors only" preset and the status of the applications
     *   count them all (a crash used to count as no error).
     */
    public const ERROR_EVENTS = ['error', 'log_error', 'log_critical', 'log_alert', 'log_emergency'];

    /**
     * @description Event types of a change of data - the "changes" preset of a log list and the
     *   "Změny dat" metric of a dashboard (DashboardContext).
     */
    public const CHANGE_EVENTS = ['create', 'update', 'delete', 'soft_delete', 'hard_delete', 'restore', 'force_delete_all'];

    /**
     * @description Event types of a change of data in this log - the "changes" preset of its log
     *   list (AuditLogController) and the "Změny dat" metric of its dashboard (AppLogMetrics). A log
     *   whose rows have their own event types (a reservation created, a template applied …)
     *   overrides it, so its changes are counted too.
     * @return array<int, string> CHANGE_EVENTS by default.
     */
    public static function changeEvents(): array
    {
        return self::CHANGE_EVENTS;
    }

    /**
     * @description Event types of signing in, out and of the passwords (AuthController,
     *   PasswordResetController …) - the "auth" preset of a log list (dashboard activity filter).
     */
    public const AUTH_EVENTS = [
        'login_success', 'login_failed', 'login_blocked', 'login_denied', 'login_captcha_failed',
        'login_2fa_challenge_sent', 'login_2fa_code_invalid', 'login_2fa_code_resent', 'logout',
        'refresh_token_reuse', 'password_confirmed', 'password_confirmation_failed',
        'password_reset_requested', 'password_reset_completed', 'password_reset_failed',
        'password_reset_email_rate_limited', 'PasswordChanged', 'password_change_denied',
        'password_notification_rate_limited', 'password_link_sent', 'account_activated',
        'two_factor_disabled',
    ];

    /**
     * @description Event types of a refused sign-in - the "Neúspěšná přihlášení" metric of the core
     *   dashboard (CoreDashboardSource).
     */
    public const LOGIN_FAILED_EVENTS = ['login_failed', 'login_blocked', 'login_denied', 'login_captcha_failed', 'login_2fa_code_invalid'];

    /**
     * @description Rows carry only `created_at`, set by the application (booted()) - never the
     *   default of the database: its CURRENT_TIMESTAMP is UTC (MariaDB in a container, SQLite) and
     *   the application reads the column in its own time zone (config app.timezone).
     */
    public $timestamps = false;

    /** @var array<int, string> Columns written by LogsActivity. */
    protected $fillable = [
        'origin', 'event_type', 'module', 'description',
        'affected_entity_type', 'affected_entity_id', 'user_id',
        'context_data', 'user_id_plain', 'user_plain', 'request_id',
    ];

    /**
     * @var array<string, string>
     * @note `context_data` must stay cast to 'array': LogsActivity passes a raw array, so the
     *   payload is encoded exactly once.
     */
    protected $casts = [
        'created_at'   => 'datetime',
        'context_data' => 'array',
    ];

    /**
     * @description A new row gets the time of the application (see $timestamps) and the id of
     *   the request / queued job that writes it (Actor, issue #82 - the link from the history of a
     *   record to its log rows).
     * @return void
     */
    protected static function booted(): void
    {
        static::creating(function (AuditLog $log): void {
            $log->created_at ??= now();
            $log->request_id ??= app(Actor::class)->requestId();
        });
    }

    /**
     * @description Account that triggered the event (null for a guest, a client of a portal or a
     *   deleted account - `user_plain` keeps the e-mail).
     * @return BelongsTo
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
