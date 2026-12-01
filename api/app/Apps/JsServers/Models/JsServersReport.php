<?php
/**
 * @file JsServersReport.php
 * @path app/Apps/JsServers/Models/JsServersReport.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One accepted report of a server (js_servers_reports) - the run of the system status
 *   of the installation (see the migration). Written only by ReportReceiver, deleted after
 *   RETENTION_DAYS (js-servers:prune) or with its server.
 * @dependencies JsServersServer
 */

namespace App\Apps\JsServers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $server_id
 * @property string $nonce Nonce of the report (32 hex, unique per server).
 * @property \Illuminate\Support\Carbon $received_at When the central installation accepted it.
 * @property string $status ok | warn | fail of the run.
 * @property string $trigger schedule | manual | watchdog.
 * @property int $run_id Id of the run at the server.
 * @property \Illuminate\Support\Carbon|null $run_at Time of the run at the server.
 * @property int $duration_ms Length of the run.
 * @property string $version Version of the installation.
 * @property string $environment Environment of the installation.
 * @property array<int, array{key: string, status: string, code: string, values: array<string, int|float|bool|string>}> $checks
 * @property int $failed Failing checks.
 * @property int $warnings Warning checks.
 */
class JsServersReport extends Model
{
    /** @description Days a report is kept. */
    public const RETENTION_DAYS = 7;

    public $timestamps = false;

    protected $table = 'js_servers_reports';

    protected $guarded = ['id'];

    protected $casts = [
        'received_at' => 'datetime',
        'run_at'      => 'datetime',
        'run_id'      => 'integer',
        'duration_ms' => 'integer',
        'checks'      => 'array',
        'failed'      => 'integer',
        'warnings'    => 'integer',
    ];

    /**
     * @description The server of the report.
     * @return BelongsTo<JsServersServer, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(JsServersServer::class, 'server_id');
    }
}
