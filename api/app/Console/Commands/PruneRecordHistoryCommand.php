<?php
/**
 * @file PruneRecordHistoryCommand.php
 * @path app/Console/Commands/PruneRecordHistoryCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Daily clean-up of the history of records (issue #82): removes the entries of
 *   records that no longer exist. A record deleted through its model takes its history with it at
 *   once (RecordHistory::forget()); this catches the rows deleted without model events - emptying
 *   a trash in one query, a cascade of the database, a deletion by hand - so the history (with its
 *   personal values) never outlives its record by more than a day (GDPR storage limitation).
 * @note A record in the trash still exists (it can be restored) and keeps its history. The entries
 *   of a part live as long as the record they belong to. Types no longer registered (a removed
 *   application) are left alone - their tables are not the core's.
 * @dependencies RecordHistory, CoreRecordHistory.
 */

namespace App\Console\Commands;

use App\Models\Core\CoreRecordHistory;
use App\Support\History\RecordHistory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PruneRecordHistoryCommand extends Command
{
    /** @description Record ids checked per query. */
    private const CHUNK = 1000;

    /**
     * @description Name and signature of the Artisan command.
     * @var string
     */
    protected $signature = 'history:prune';

    /**
     * @description Short description shown by `php artisan list`.
     * @var string
     */
    protected $description = 'Deletes the history entries of records that no longer exist.';

    /**
     * @description Deletes the entries of the missing records, prints the count (also to the log).
     * @return int Exit code (0 = success).
     */
    public function handle(): int
    {
        $deleted = 0;
        foreach (RecordHistory::types() as $type => $definition) {
            if (!$definition->record) {
                continue;
            }
            // the record's own entries, then the entries of its parts
            $deleted += $this->prune($type, $definition->model, 'record_type', 'record_id');
            $deleted += $this->prune($type, $definition->model, 'parent_type', 'parent_id');
        }

        $this->info("Deleted history entries of missing records: {$deleted}.");
        if ($deleted > 0) {
            Log::info('history:prune', ['deleted' => $deleted]);
        }

        return self::SUCCESS;
    }

    /**
     * @description Deletes the entries pointing to missing records of one type.
     * @param string $type History type of the record.
     * @param class-string<\Illuminate\Database\Eloquent\Model> $model Model of the record.
     * @param string $typeColumn `record_type` | `parent_type`.
     * @param string $idColumn `record_id` | `parent_id`.
     * @return int Deleted entries.
     */
    private function prune(string $type, string $model, string $typeColumn, string $idColumn): int
    {
        $record = new $model();
        $deleted = 0;
        $after = 0;
        do {
            $ids = CoreRecordHistory::query()
                ->where($typeColumn, $type)
                ->where($idColumn, '>', $after)
                ->distinct()
                ->orderBy($idColumn)
                ->limit(self::CHUNK)
                ->pluck($idColumn)
                ->all();
            if ($ids === []) {
                break;
            }
            $after = end($ids);
            // without the global scopes - a record in the trash still exists
            $existing = $record->newQueryWithoutScopes()->whereKey($ids)->pluck($record->getKeyName())->map(fn ($id) => (int) $id)->all();
            $missing = array_values(array_diff($ids, $existing));
            if ($missing !== []) {
                $deleted += CoreRecordHistory::query()->where($typeColumn, $type)->whereIn($idColumn, $missing)->delete();
            }
        } while (count($ids) === self::CHUNK);

        return $deleted;
    }
}
