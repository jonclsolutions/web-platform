<?php
/**
 * @file AuditLogSchema.php
 * @path app/Support/Database/AuditLogSchema.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Columns of an audit log table (the shape of AuditLog: core_logs and the log of
 *   every application) - one definition for the migration of a new application and the test
 *   schema, so a new log never drifts from the shared controller / resource / LogsActivity.
 * @usage `Schema::create('blog_logs', fn (Blueprint $t) => AuditLogSchema::columns($t, 'blog_logs'));`
 *   (columns() adds the indexes too; indexes() alone serves a migration of an existing table;
 *   addRequestId() adds the request id of issue #82 to an existing log)
 * @dependencies users (foreign key of the author).
 */

namespace App\Support\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

final class AuditLogSchema
{
    /**
     * @description Adds the columns of an audit log.
     * @param Blueprint $table Table being created.
     * @param string $name Table name (name of the foreign key).
     * @return void
     */
    public static function columns(Blueprint $table, string $name): void
    {
        $table->increments('id');
        // written by the application in its own zone (AuditLog::booted); the default of the
        // database (UTC in the containers) is only a fallback for rows inserted by hand
        $table->dateTime('created_at')->useCurrent();
        $table->string('origin')->nullable();
        $table->string('event_type', 50);
        $table->string('module', 100);
        $table->string('description', 1000);
        $table->string('affected_entity_type', 50)->nullable();
        $table->unsignedBigInteger('affected_entity_id')->nullable();
        $table->unsignedInteger('user_id')->nullable();
        $table->text('context_data')->nullable();
        $table->string('user_id_plain')->nullable();
        $table->string('user_plain')->nullable();
        $table->foreign('user_id', "fk_{$name}_user_id")->references('id')->on('users')->nullOnDelete();
        self::indexes($table, $name);
        self::requestId($table, $name);
    }

    /**
     * @description Id of the request / queued job that wrote the row (Actor::requestId(), issue
     *   #82) with its index - the history of a record links its entries to their log rows by it.
     * @param Blueprint $table Table being created or changed.
     * @param string $name Table name (name of the index).
     * @return void
     */
    public static function requestId(Blueprint $table, string $name): void
    {
        $table->char('request_id', 36)->nullable();
        $table->index('request_id', "{$name}_request_id_index");
    }

    /**
     * @description Adds the request id to an existing log table (migration of a log).
     * @param string $name Table name.
     * @return void Nothing when the table is missing or has it.
     */
    public static function addRequestId(string $name): void
    {
        if (Schema::hasTable($name) && !Schema::hasColumn($name, 'request_id')) {
            Schema::table($name, fn (Blueprint $t) => self::requestId($t, $name));
        }
    }

    /**
     * @description Removes the request id from a log table (down of the migration).
     * @param string $name Table name.
     * @return void
     */
    public static function dropRequestId(string $name): void
    {
        if (Schema::hasTable($name) && Schema::hasColumn($name, 'request_id')) {
            Schema::table($name, function (Blueprint $t) use ($name) {
                $t->dropIndex("{$name}_request_id_index");
                $t->dropColumn('request_id');
            });
        }
    }

    /**
     * @description Indexes of an audit log: the date (lists sorted by it, "entries in the last 24
     *   hours", last activity) and the event type with the date (errors and the last error). The
     *   status of the applications reads them every few seconds, so a large log must not be scanned.
     * @param Blueprint $table Table being created or changed.
     * @param string $name Table name (names of the indexes).
     * @return void
     */
    public static function indexes(Blueprint $table, string $name): void
    {
        $table->index('created_at', self::dateIndex($name));
        $table->index(['event_type', 'created_at'], self::eventIndex($name));
    }

    /**
     * @description Name of the date index of a log table.
     * @param string $name Table name.
     * @return string
     */
    public static function dateIndex(string $name): string
    {
        return "{$name}_created_at_index";
    }

    /**
     * @description Name of the event type + date index of a log table.
     * @param string $name Table name.
     * @return string
     */
    public static function eventIndex(string $name): string
    {
        return "{$name}_event_type_created_at_index";
    }
}
