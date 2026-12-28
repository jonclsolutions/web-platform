<?php
/**
 * @file PublicTicketResource.php
 * @path app/Apps/Helpdesk/Http/Resources/PublicTicketResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A report for its client: what he sent, the state, the answers. Never the internal
 *   notes, the priority, the browser nor the name of the person who answered.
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
class PublicTicketResource extends JsonResource
{
    /**
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'number' => $this->number,
            'project_name' => $this->project?->name,
            'type' => $this->type,
            'impact' => $this->impact,
            'status' => $this->status,
            'summary' => str((string) preg_replace('/\s+/u', ' ', $this->description))->limit(90)->toString(),
            'reporter_name' => $this->reporter_name,
            'created_at' => AppTime::api($this->created_at),
            'updated_at' => AppTime::api($this->updated_at),
        ] + ($this->relationLoaded('messages') ? [
            'can_answer' => $this->takesAnswers(),
            'description' => $this->description,
            'place' => $this->place,
            'happened' => $this->happened,
            'version' => $this->version,
            'attachments' => CoreAttachmentResource::collection($this->attachments),
            'messages' => $this->messages->where('is_internal', false)->map(fn (HelpdeskMessage $message) => [
                'author' => $message->author,
                'author_name' => $message->author === HelpdeskMessage::AUTHOR_CLIENT ? $message->author_name : '',
                'body' => $message->body,
                'attachments' => CoreAttachmentResource::collection($message->attachments),
                'created_at' => AppTime::api($message->created_at),
            ])->values()->all(),
        ] : []);
    }
}
