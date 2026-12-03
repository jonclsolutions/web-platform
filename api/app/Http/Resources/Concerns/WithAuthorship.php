<?php
/**
 * @file WithAuthorship.php
 * @path app/Http/Resources/Concerns/WithAuthorship.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The author of a record in an API resource of the administration (issue #82): the
 *   columns of Authorship (`created_by_type / _label / _id`, `updated_by_*`) - the same flat
 *   keys as a model answered without a resource, so the admin reads them one way everywhere - and
 *   `history_type`, the type of the history of the record (RecordHistory) for its "History" button
 *   (null = the record has none).
 * @security Only for a signed-in administrator: a public answer (website, e-shop, portal) never
 *   carries the e-mail of an admin, even when it shares the resource.
 * @dependencies Authorship, HasAuthorship (the model), RecordHistory, App\Models\User.
 */

namespace App\Http\Resources\Concerns;

use App\Models\User;
use App\Support\Audit\Authorship;
use App\Support\History\RecordHistory;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;

trait WithAuthorship
{
    /**
     * @description The author columns of the record - empty for a public request or a model
     *   without an author.
     * @param Request $request
     * @return array<string, string|int|null>
     */
    protected function authorshipFields(Request $request): array
    {
        if (!$request->user() instanceof User || !method_exists($this->resource, 'authorship')) {
            return [];
        }
        $fields = [];
        foreach (Authorship::COLUMNS as $column) {
            $value = $this->resource->getAttribute($column);
            $fields[$column] = match (true) {
                $value === null => null,
                str_ends_with($column, '_id') => (int) $value,
                $value instanceof \DateTimeInterface => AppTime::api($value),
                default => $value,
            };
        }
        // the type of its history (the "History" button of the detail) - only a record with one
        $type = RecordHistory::typeOf($this->resource::class);
        $fields['history_type'] = $type !== null && RecordHistory::types()[$type]->record ? $type : null;

        return $fields;
    }
}
