<?php
/**
 * @file HasAuthorship.php
 * @path app/Models/Concerns/HasAuthorship.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Who created a record and who changed it last (issue #82): fills the columns of
 *   Authorship (`created_by_*`, `updated_by_*` with its time `updated_by_at`) from the current
 *   Actor - on create both, on a change of a tracked attribute the `updated_by_*`. Nobody writes them by hand: the values sent
 *   with a request are always overwritten (an author cannot be forged).
 * @note A model lists the attributes the application changes by itself (a counter, the time of
 *   the last report, a cached value) in `UNTRACKED_ATTRIBUTES` - a change of only those does not
 *   make the actor the last author (and is not in the history either - HasHistory).
 * @note Mass updates of the query builder (`Model::where()->update()`) do not fire model events -
 *   they do not change the author (the same as `updated_at` would not without touch()).
 * @dependencies Actor, Authorship (table columns).
 */

namespace App\Models\Concerns;

use App\Support\Audit\Actor;
use App\Support\Audit\Authorship;
use Illuminate\Database\Eloquent\Model;

trait HasAuthorship
{
    /**
     * @description The time of the last author is a date (ISO in the API, a Carbon in the code).
     * @return void
     */
    public function initializeHasAuthorship(): void
    {
        $this->mergeCasts(['updated_by_at' => 'datetime']);
    }

    /**
     * @description Fills the author on create and the last author on a tracked change.
     * @return void
     */
    public static function bootHasAuthorship(): void
    {
        static::creating(function (Model $model) {
            $actor = app(Actor::class)->current();
            foreach (['created_by', 'updated_by'] as $prefix) {
                $model->setAttribute("{$prefix}_type", $actor['type']);
                $model->setAttribute("{$prefix}_label", $actor['label']);
                $model->setAttribute("{$prefix}_id", $actor['id']);
            }
            $model->setAttribute('updated_by_at', $model->freshTimestamp());
        });

        static::updating(function (Model $model) {
            // A forged author of the request is thrown away first.
            foreach (Authorship::COLUMNS as $column) {
                if ($model->isDirty($column)) {
                    $model->setAttribute($column, $model->getOriginal($column));
                }
            }
            if (!$model->hasTrackedChanges()) {
                return;
            }
            $actor = app(Actor::class)->current();
            $model->setAttribute('updated_by_type', $actor['type']);
            $model->setAttribute('updated_by_label', $actor['label']);
            $model->setAttribute('updated_by_id', $actor['id']);
            $model->setAttribute('updated_by_at', $model->freshTimestamp());
        });
    }

    /**
     * @description Whether the pending change touches an attribute people care about (not only
     *   timestamps, the author or UNTRACKED_ATTRIBUTES).
     * @return bool
     */
    public function hasTrackedChanges(): bool
    {
        $ignored = array_merge(Authorship::COLUMNS, $this->untrackedAttributes(), [$this->getCreatedAtColumn(), $this->getUpdatedAtColumn()]);

        return array_diff(array_keys($this->getDirty()), $ignored) !== [];
    }

    /**
     * @description Attributes the application changes by itself (UNTRACKED_ATTRIBUTES of the model).
     * @return array<int, string>
     */
    public function untrackedAttributes(): array
    {
        return defined(static::class . '::UNTRACKED_ATTRIBUTES') ? static::UNTRACKED_ATTRIBUTES : [];
    }

    /**
     * @description The author and the last author for the API (`created_by` / `updated_by`).
     * @return array{created_by: array, updated_by: array}
     */
    public function authorship(): array
    {
        $part = fn (string $prefix, ?string $timeColumn) => [
            'type'  => $this->getAttribute("{$prefix}_type") ?? Actor::UNKNOWN,
            'label' => $this->getAttribute("{$prefix}_label") ?? Actor::UNKNOWN,
            'id'    => $this->getAttribute("{$prefix}_id") !== null ? (int) $this->getAttribute("{$prefix}_id") : null,
            'at'    => $timeColumn ? $this->getAttribute($timeColumn) : null,
        ];

        return [
            'created_by' => $part('created_by', $this->getCreatedAtColumn()),
            // when the last author changed it - not `updated_at`, which moves with the untracked attributes too
            'updated_by' => $part('updated_by', 'updated_by_at'),
        ];
    }
}
