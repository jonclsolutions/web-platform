<?php
/**
 * @file 2026_11_30_000002_index_audit_logs.php
 * @path api/database/migrations/2026_11_30_000002_index_audit_logs.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Indexes of the existing audit logs (core_logs and the log of every installed
 *   application, found through the registry): the date and the event type with the date. The page
 *   Applications reads the counts of entries and errors of every log every 10 seconds; without
 *   the indexes a large log was scanned whole each time (a slow server and a false warning).
 *   A table that has an index already is skipped, so a log created later by
 *   AuditLogSchema::columns() (which adds the indexes itself) is left as it is.
 * @note down() drops only the indexes this migration created (those of tables that exist).
 * @dependencies AppRegistry (log models of the installed applications), AuditLogSchema (names).
 */

use App\Support\Apps\AppManifest;
use App\Support\Apps\AppRegistry;
use App\Support\Database\AuditLogSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the missing indexes to every existing audit log.
     * @return void
     */
    public function up(): void
    {
        foreach ($this->tables() as $table) {
            $date = AuditLogSchema::dateIndex($table);
            $event = AuditLogSchema::eventIndex($table);
            $needsDate = !Schema::hasIndex($table, $date);
            $needsEvent = !Schema::hasIndex($table, $event);
            if (!$needsDate && !$needsEvent) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($needsDate, $needsEvent, $date, $event) {
                if ($needsDate) {
                    $t->index('created_at', $date);
                }
                if ($needsEvent) {
                    $t->index(['event_type', 'created_at'], $event);
                }
            });
        }
    }

    /**
     * @description Drops the indexes again.
     * @return void
     */
    public function down(): void
    {
        foreach ($this->tables() as $table) {
            foreach ([AuditLogSchema::dateIndex($table), AuditLogSchema::eventIndex($table)] as $index) {
                if (Schema::hasIndex($table, $index)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropIndex($index));
                }
            }
        }
    }

    /**
     * @description The audit log tables that exist: the core one and the one of every installed
     *   application.
     * @return array<int, string>
     */
    private function tables(): array
    {
        $tables = ['core_logs'];
        foreach (AppRegistry::installed() as $app) {
            /** @var AppManifest $app */
            $model = $app->logModel();
            $tables[] = (new $model())->getTable();
        }

        return array_values(array_filter(array_unique($tables), fn (string $table) => Schema::hasTable($table)));
    }
};
