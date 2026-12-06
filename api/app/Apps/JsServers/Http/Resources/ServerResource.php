<?php
/**
 * @file ServerResource.php
 * @path app/Apps/JsServers/Http/Resources/ServerResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One registered server in the answers of JS Servery - never its key (shown only once,
 *   ServerController::credentials()).
 * @note The author of the record for the admin (issue #82): WithAuthorship.
 * @dependencies JsServersServer
 */

namespace App\Apps\JsServers\Http\Resources;

use App\Apps\JsServers\Models\JsServersServer;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

/**
 * @mixin JsServersServer
 */
class ServerResource extends JsonResource
{
    use WithAuthorship;

    /**
     * @description The server without its key.
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                => (int) $this->id,
            'name'              => (string) $this->name,
            'domain'            => (string) $this->domain,
            // own note of the administrators (issue #89), null without one
            'note'              => $this->note,
            'report_id'         => (string) $this->report_id,
            'is_blocked'        => (bool) $this->is_blocked,
            // blocked | never | silent | ok | warn | fail (JsServersServer::state())
            'state'             => $this->state(),
            'secret_rotated_at' => AppTime::api($this->secret_rotated_at),
            'last_report_at'    => AppTime::api($this->last_report_at),
            'first_report_at'   => AppTime::api($this->first_report_at),
            'blocked_at'        => AppTime::api($this->blocked_at),
            // the last refused report of this server: time | blocked | signature | invalid | replay
            'refused_at'        => AppTime::api($this->refused_at),
            'refused_reason'    => $this->refused_reason,
            'last_status'       => $this->last_status,
            'last_version'      => $this->last_version,
            'last_failed'       => (int) $this->last_failed,
            'last_warnings'     => (int) $this->last_warnings,
            'created_at'        => AppTime::api($this->created_at),
            'updated_at'        => AppTime::api($this->updated_at),
        ] + $this->authorshipFields($request);
    }
}
