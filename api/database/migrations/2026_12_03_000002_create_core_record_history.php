<?php
/**
 * @file 2026_12_03_000002_create_core_record_history.php
 * @path api/database/migrations/2026_12_03_000002_create_core_record_history.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The history of records (issue #82, RecordHistory): one row per change of a record
 *   or of its part - the record, the part's record, the event, the changed fields, the actor and
 *   the id of the request / job. Indexes: the history of a record, the parts of a record (both
 *   newest first by id) and the rows of one request (the link to the audit log, a bulk action).
 * @note No foreign keys: a record of any application, and the e-mail of an admin stays after the
 *   account is deleted (decision of the owner). Short index names - the default name would pass
 *   the 64 characters of MySQL / MariaDB.
 * @dependencies -
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the table.
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasTable('core_record_history')) {
            return;
        }
        Schema::create('core_record_history', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('record_type', 60);
            $t->unsignedBigInteger('record_id');
            $t->string('record_label', 255)->nullable();
            $t->string('parent_type', 60)->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('event', 20);
            $t->longText('changes')->nullable();
            $t->string('actor_type', 10);
            $t->string('actor_label', 255);
            $t->unsignedInteger('actor_id')->nullable();
            $t->char('request_id', 36)->nullable();
            $t->dateTime('created_at');
            $t->index(['record_type', 'record_id', 'id'], 'crh_record_index');
            $t->index(['parent_type', 'parent_id', 'id'], 'crh_parent_index');
            $t->index('request_id', 'crh_request_index');
        });
    }

    /**
     * @description Drops the table (the history is lost, the records stay).
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('core_record_history');
    }
};
