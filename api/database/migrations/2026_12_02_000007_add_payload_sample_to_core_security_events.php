<?php
/**
 * @file 2026_12_02_000007_add_payload_sample_to_core_security_events.php
 * @path api/database/migrations/2026_12_02_000007_add_payload_sample_to_core_security_events.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Security monitoring "who tries what" (issue #84, patch 3): a sample of the request
 *   of an exploring event - what exactly was tried (CoreSecurityEvent::payloadSample()):
 *   - `payload_sample` the first request of the event window: method, address with its query and
 *     at most 2 KB of its body, the values of passwords, tokens, cards… hidden;
 *   - `payload_hash`   SHA-256 of the whole query + body (the same exploit from other IPs);
 *   - `payload_size`   size of the body in bytes.
 *   Never of a login, password, activation or public form, never of a request with a token or a
 *   cookie (data of a real person); kept `security_monitoring.payload_retention_days` (30), a
 *   confirmed attack keeps it as evidence. Shown to a sysadmin only (every view is logged).
 * @note down() drops the columns (the samples are lost, the events stay).
 * @dependencies Schema (table core_security_events)
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('core_security_events', 'payload_sample')) {
            Schema::table('core_security_events', function (Blueprint $table) {
                $table->text('payload_sample')->nullable()->after('request_meta')
                    ->comment('First request of the window, max 2 KB, secrets hidden - sysadmin only, 30 days');
                $table->char('payload_hash', 64)->nullable()->after('payload_sample');
                $table->unsignedInteger('payload_size')->nullable()->after('payload_hash');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('core_security_events', 'payload_sample')) {
            Schema::table('core_security_events', function (Blueprint $table) {
                $table->dropColumn(['payload_sample', 'payload_hash', 'payload_size']);
            });
        }
    }
};
