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
            'report_id'         => (string) $this->report_id,
            'is_blocked'        => (bool) $this->is_blocked,
            // blocked | never | silent | ok | warn | fail (JsServersServer::state())
            'state'             => $this->state(),
            'secret_rotated_at' => $this->secret_rotated_at?->toIso8601ZuluString(),
            'last_report_at'    => $this->last_report_at?->toIso8601ZuluString(),
            'first_report_at'   => $this->first_report_at?->toIso8601ZuluString(),
            'blocked_at'        => $this->blocked_at?->toIso8601ZuluString(),
            // the last refused report of this server: time | blocked | signature | invalid | replay
            'refused_at'        => $this->refused_at?->toIso8601ZuluString(),
            'refused_reason'    => $this->refused_reason,
            'last_status'       => $this->last_status,
            'last_version'      => $this->last_version,
            'last_failed'       => (int) $this->last_failed,
            'last_warnings'     => (int) $this->last_warnings,
            'created_at'        => $this->created_at?->toIso8601ZuluString(),
            'updated_at'        => $this->updated_at?->toIso8601ZuluString(),
        ] + $this->authorshipFields($request);
    }
}
