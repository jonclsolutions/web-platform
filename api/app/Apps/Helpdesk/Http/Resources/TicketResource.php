<?php
/**
 * @file TicketResource.php
 * @path app/Apps/Helpdesk/Http/Resources/TicketResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A report for the administration: the row of the list; the detail adds the description,
 *   the technical values, the attachments and the messages (also the internal notes).
 * @dependencies HelpdeskTicket, CoreAttachmentResource.
 */

namespace App\Apps\Helpdesk\Http\Resources;

use App\Apps\Helpdesk\Models\HelpdeskMessage;
use App\Apps\Helpdesk\Models\HelpdeskTicket;
use App\Http\Resources\Core\CoreAttachmentResource;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HelpdeskTicket
 */
class TicketResource extends JsonResource
{
    /**
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'project_id' => $this->project_id,
            'project_name' => $this->project?->name,
            'client' => $this->project?->client,
            'source' => $this->source,
            'is_verified' => $this->is_verified,
            'type' => $this->type,
            'impact' => $this->impact,
            'priority' => $this->priority,
            'status' => $this->status,
            'summary' => str((string) preg_replace('/\s+/u', ' ', $this->description))->limit(90)->toString(),
            'reporter_name' => $this->reporter_name,
            'reporter_email' => $this->reporter_email,
            'created_at' => AppTime::api($this->created_at),
            'updated_at' => AppTime::api($this->updated_at),
            'resolved_at' => AppTime::api($this->resolved_at),
        ] + ($this->relationLoaded('messages') ? [
            'description' => $this->description,
            'place' => $this->place,
            'happened' => $this->happened,
            'version' => $this->version,
            'browser' => $this->browser,
            'lang' => $this->lang,
            'attachments' => CoreAttachmentResource::collection($this->attachments),
            'messages' => $this->messages->map(fn (HelpdeskMessage $message) => [
                'id' => $message->id,
                'author' => $message->author,
                'author_name' => $message->author_name,
                'is_internal' => $message->is_internal,
                'body' => $message->body,
                'attachments' => CoreAttachmentResource::collection($message->attachments),
                'created_at' => AppTime::api($message->created_at),
            ])->all(),
        ] : []);
    }
}
