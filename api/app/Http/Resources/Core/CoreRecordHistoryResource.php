<?php
/**
 * @file CoreRecordHistoryResource.php
 * @path app/Http/Resources/Core/CoreRecordHistoryResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description API shape of one entry of the history of a record (issue #82): when, the event,
 *   who (type + e-mail of the admin / the type), which record (the record itself or one of its
 *   parts with its name), the changed fields and the request it came from (the link to its audit
 *   log rows; `batch_size` = it was one of n records changed by one bulk action).
 * @note `changes`: `[{field, old?, new?, old_label?, new_label?, hidden?, truncated?}]` - `hidden`
 *   = a secret changed (no values), `truncated` = a long value cut (RecordHistory::MAX_VALUE_LENGTH),
 *   `*_label` = the name of the record a reference points to. `has_log` = the request wrote a row
 *   into the log of the record's application.
 * @note A field the reader may not see (`record_history_hidden_fields` of the controller) comes
 *   as `hidden` - like a secret.
 * @dependencies CoreRecordHistory, CoreRecordHistoryController (batch sizes, hidden fields of the page).
 */

namespace App\Http\Resources\Core;

use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CoreRecordHistoryResource extends JsonResource
{
    /**
     * @description The entry.
     * @param Request $request Current request (`record_history_batches` of the controller).
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $batches = (array) $request->attributes->get('record_history_batches', []);
        $logged = (array) $request->attributes->get('record_history_logged', []);
        $hidden = $this->parent_type === null ? (array) $request->attributes->get('record_history_hidden_fields', []) : [];
        $changes = array_map(
            fn (array $change) => in_array($change['field'] ?? null, $hidden, true) ? ['field' => $change['field'], 'hidden' => true] : $change,
            $this->changes ?? []
        );

        return [
            'id'         => $this->id,
            'at'         => AppTime::api($this->created_at),
            'event'      => $this->event,
            'record'     => [
                'type'  => $this->record_type,
                'id'    => $this->record_id,
                'label' => $this->record_label,
                // false = a part of the record (an item, a variant, an attachment…)
                'own'   => $this->parent_type === null,
            ],
            'actor'      => ['type' => $this->actor_type, 'label' => $this->actor_label],
            'changes'    => $changes,
            'request_id' => $this->request_id,
            // the request wrote a row into the log of the record's application (the link "Záznam v logu")
            'has_log'    => $this->request_id !== null && in_array($this->request_id, $logged, true),
            // a part of the record is never "one of a bulk action" - only records of one kind count
            'batch_size' => $this->request_id !== null && $this->parent_type === null ? ($batches["{$this->request_id}|{$this->record_type}"] ?? 1) : 1,
        ];
    }
}
