<?php
/**
 * @file CoreSystemCheck.php
 * @path app/Models/Core/CoreSystemCheck.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One run of the system checks (Core → Stav systému): the overall state, the result
 *   of every check and the checks whose problem e-mail is still open. Written only by
 *   App\Support\SystemStatus\SystemStatus; read only through the sysadmin endpoints
 *   (CoreSystemStatusController) and the Core badge (CoreNotificationSource). Kept
 *   `system_status.retention_days`.
 * @dependencies table core_system_checks
 */

namespace App\Models\Core;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $status ok | warn | fail (the worst result).
 * @property string $trigger schedule | manual | watchdog.
 * @property array<int, array{key: string, status: string, code: string, values: array<string, int|float|bool|string>}> $checks
 * @property array<string, mixed>|null $open_alerts Alert state of the e-mails (SystemStatusAlerts::state()).
 * @property int $duration_ms How long the run took.
 * @property \Illuminate\Support\Carbon|null $created_at Time of the run.
 */
class CoreSystemCheck extends Model
{
    public const TRIGGER_SCHEDULE = 'schedule';
    public const TRIGGER_MANUAL = 'manual';
    /** @description Run by the queue worker because the scheduler stopped (SystemStatusWatchdog). */
    public const TRIGGER_WATCHDOG = 'watchdog';

    public const UPDATED_AT = null;

    protected $table = 'core_system_checks';

    protected $fillable = ['status', 'trigger', 'checks', 'open_alerts', 'duration_ms'];

    protected $casts = [
        'checks' => 'array',
        'open_alerts' => 'array',
        'duration_ms' => 'integer',
        'created_at' => 'datetime',
    ];

    /**
     * @description Keys of the checks with the given state.
     * @param string $status ok | warn | fail | skip.
     * @return array<int, string>
     */
    public function keysWith(string $status): array
    {
        return array_values(array_map(
            fn (array $check) => (string) $check['key'],
            array_filter($this->checks ?? [], fn (array $check) => ($check['status'] ?? null) === $status)
        ));
    }

    /**
     * @description Number of checks needing attention (failed + warning).
     * @return int
     */
    public function problemCount(): int
    {
        return count($this->keysWith('fail')) + count($this->keysWith('warn'));
    }
}
