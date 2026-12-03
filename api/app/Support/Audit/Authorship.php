<?php
/**
 * @file Authorship.php
 * @path app/Support/Audit/Authorship.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The columns of the author of a record (issue #82) - one definition for the
 *   migrations of the core and of every application and for the schemas of the tests:
 *   `created_by_type`, `created_by_label`, `created_by_id` (who created it) and the same
 *   `updated_by_*` (who changed it last). Type = Actor::TYPES, label = the e-mail of the admin or
 *   the type, id = the account (null when deleted - the label stays); `updated_by_at` = when the
 *   last author changed it (`updated_at` moves also with the attributes the application changes by
 *   itself - audit 2026-12-03 #1).
 * @note addUpdatedAt() / dropUpdatedAt(): the time of the last author for a table that got the
 *   other columns before it existed (older rows keep null - the time is not known).
 * @note addTo() adds the columns to an existing table and marks the existing rows `unknown`
 *   (they were created before the authorship existed - decision of the owner); dropFrom() removes
 *   them again. Both skip a missing table / existing columns, so a migration may run twice.
 * @dependencies Schema, DB, Actor.
 */

namespace App\Support\Audit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class Authorship
{
    /** @description Every column of the author (they are never part of a history entry). */
    public const COLUMNS = [
        'created_by_type', 'created_by_label', 'created_by_id',
        'updated_by_type', 'updated_by_label', 'updated_by_id', 'updated_by_at',
    ];

    /**
     * @description The columns on a table being created / changed (migrations, test schemas).
     *   No index: four values of the type are no help to the database, and the name of an index
     *   on the longest tables would pass the 64 characters of MySQL / MariaDB.
     * @param Blueprint $table
     * @return void
     */
    public static function columns(Blueprint $table): void
    {
        foreach (['created_by', 'updated_by'] as $prefix) {
            $table->string("{$prefix}_type", 10)->nullable();
            $table->string("{$prefix}_label", 255)->nullable();
            $table->unsignedInteger("{$prefix}_id")->nullable();
        }
        $table->dateTime('updated_by_at')->nullable();
    }

    /**
     * @description Adds the columns to an existing table and marks its rows `unknown`.
     * @param string $table Table name.
     * @return void
     */
    public static function addTo(string $table): void
    {
        if (!Schema::hasTable($table) || Schema::hasColumn($table, 'created_by_type')) {
            return;
        }
        Schema::table($table, fn (Blueprint $t) => self::columns($t));
        DB::table($table)->update([
            'created_by_type' => Actor::UNKNOWN, 'created_by_label' => Actor::UNKNOWN,
            'updated_by_type' => Actor::UNKNOWN, 'updated_by_label' => Actor::UNKNOWN,
        ]);
    }

    /**
     * @description Removes the columns from a table (down of a migration).
     * @param string $table Table name.
     * @return void
     */
    public static function dropFrom(string $table): void
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'created_by_type')) {
            return;
        }
        $existing = array_values(array_filter(self::COLUMNS, fn (string $column) => Schema::hasColumn($table, $column)));
        Schema::table($table, fn (Blueprint $t) => $t->dropColumn($existing));
    }

    /**
     * @description Adds the time of the last author to a table that already has the other columns
     *   (older rows stay null - when their last author changed them is not known).
     * @param string $table Table name.
     * @return void Nothing when the table is missing or has it.
     */
    public static function addUpdatedAt(string $table): void
    {
        if (Schema::hasTable($table) && !Schema::hasColumn($table, 'updated_by_at')) {
            Schema::table($table, fn (Blueprint $t) => $t->dateTime('updated_by_at')->nullable());
        }
    }

    /**
     * @description Removes the time of the last author (down of its migration).
     * @param string $table Table name.
     * @return void
     */
    public static function dropUpdatedAt(string $table): void
    {
        if (Schema::hasTable($table) && Schema::hasColumn($table, 'updated_by_at')) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('updated_by_at'));
        }
    }
}
