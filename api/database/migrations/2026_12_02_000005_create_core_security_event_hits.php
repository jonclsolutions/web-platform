<?php
/**
 * @file 2026_12_02_000005_create_core_security_event_hits.php
 * @path api/database/migrations/2026_12_02_000005_create_core_security_event_hits.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Security monitoring "who tries what" (issue #84, patch 1): `core_security_event_hits`
 *   - the requests behind one aggregated security event. One row per distinct method + path +
 *   query parameter names + note of the event (its count grows), at most
 *   CoreSecurityEvent::MAX_HITS rows per event - the event row keeps counting the occurrences.
 *   Without it an aggregated event showed only the first path of its 5-minute window.
 *   Plus `core_security_events.request_meta` - short metadata of the first request of the event
 *   (host, referer without its query, content type and length, language, protocol, names of the
 *   query parameters), kept apart from `context_data` so the context of the existing events is
 *   not shortened by it.
 * @note No values of the query, no body - only the parameter NAMES (GDPR data minimization). The
 *   rows go with their event (cascade), so the retention of the events applies to them too.
 * @note down() drops the table and the column (the lists of the tried paths and the metadata are
 *   lost, the events stay).
 * @dependencies Schema (table core_security_events)
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('core_security_events', 'request_meta')) {
            Schema::table('core_security_events', function (Blueprint $table) {
                $table->text('request_meta')->nullable()->after('context_data')
                    ->comment('Metadata of the first request (JSON, max 500 chars) - never the body or query values');
            });
        }
        if (Schema::hasTable('core_security_event_hits')) {
            return;
        }
        Schema::create('core_security_event_hits', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('event_id');
            // SHA-256 of method|path|query_keys|note - the row of a repeated request.
            $table->char('hit_key', 64);
            $table->string('method', 10)->nullable();
            $table->string('path', 255);
            $table->string('query_keys', 255)->nullable()->comment('Names of the query parameters only, never their values');
            $table->string('note', 120)->nullable()->comment('What was found in the request (pattern, reason, tool) - never its value');
            $table->unsignedInteger('hits')->default(1);
            $table->dateTime('first_at');
            $table->dateTime('last_at');
            $table->unique(['event_id', 'hit_key']);
            $table->foreign('event_id')->references('id')->on('core_security_events')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_security_event_hits');
        if (Schema::hasColumn('core_security_events', 'request_meta')) {
            Schema::table('core_security_events', function (Blueprint $table) {
                $table->dropColumn('request_meta');
            });
        }
    }
};
