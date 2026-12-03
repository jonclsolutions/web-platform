<?php
/**
 * @file HasHistory.php
 * @path app/Models/Concerns/HasHistory.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The history of a record (issue #82): every creation, change, deletion and restore
 *   of the model is written into `core_record_history` (RecordHistory) - in the same database
 *   transaction as the change itself when the caller has one. The model must be a history type
 *   (RecordHistory::coreTypes() / AppManifest::historyModels()).
 * @note A part of a record (HistoryType::part) names its record by historyParent() and its own
 *   name in that history by historyLabel().
 * @note Changes outside model events (a mass update / delete through the query builder) are not
 *   written - a deleted record's rows are removed by PruneRecordHistoryCommand.
 * @dependencies RecordHistory, HasAuthorship (untracked attributes).
 */

namespace App\Models\Concerns;

use App\Support\History\RecordHistory;
use Illuminate\Database\Eloquent\Model;

trait HasHistory
{
    /** @description Naming attributes of a part, the first filled one names it (historyLabel()). */
    private const HISTORY_LABEL_ATTRIBUTES = [
        'name', 'title', 'label', 'subject', 'product_name', 'variant_name', 'sku', 'code',
        'original_filename', 'alt_text', 'username', 'display_name', 'email', 'user_email',
    ];

    /**
     * @description Hooks the model events.
     * @return void
     */
    public static function bootHasHistory(): void
    {
        static::created(fn (Model $model) => RecordHistory::record($model, RecordHistory::CREATED));
        static::updated(fn (Model $model) => RecordHistory::record($model, RecordHistory::UPDATED));
        static::deleted(fn (Model $model) => RecordHistory::deleted($model));
        if (method_exists(static::class, 'restored')) {
            static::restored(fn (Model $model) => RecordHistory::record($model, RecordHistory::RESTORED));
        }
    }

    /**
     * @description The record whose history shows the changes of this part (override in a part).
     * @return array{0: class-string<Model>, 1: int|string|null}|null [model class, id]
     */
    public function historyParent(): ?array
    {
        return null;
    }

    /**
     * @description Name of this part in the history of its record - the first filled one of the
     *   usual naming attributes (override for a better one).
     * @return string|null
     */
    public function historyLabel(): ?string
    {
        $attributes = $this->getAttributes();
        foreach (self::HISTORY_LABEL_ATTRIBUTES as $attribute) {
            $value = $attributes[$attribute] ?? null;
            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }
}
