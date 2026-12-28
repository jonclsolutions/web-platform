<?php
/**
 * @file 2026_12_27_000003_helpdesk_ticket_handling.php
 * @path app/Apps/Helpdesk/Database/Migrations/2026_12_27_000003_helpdesk_ticket_handling.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Handling of the reports: the priority and the day of the solution, the messages of a
 *   report (replies and internal notes), the entry by the link of one report, the accounts that want
 *   e-mails.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Adds the columns and the tables (each skipped when it exists). */
    public function up(): void
    {
        if (!Schema::hasColumn('helpdesk_tickets', 'priority')) {
            Schema::table('helpdesk_tickets', function (Blueprint $table) {
                $table->string('priority', 8)->default('normal')->comment('low | normal | high - set by the team');
                $table->timestamp('resolved_at')->nullable()->index()->comment('The retention counts from it');
            });
        }
        if (!Schema::hasColumn('helpdesk_sessions', 'ticket_id')) {
            Schema::table('helpdesk_sessions', function (Blueprint $table) {
                $table->foreignId('ticket_id')->nullable()->constrained('helpdesk_tickets')->cascadeOnDelete()->comment('Entry by the link of one report');
            });
        }
        if (!Schema::hasTable('helpdesk_messages')) {
            Schema::create('helpdesk_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('ticket_id')->constrained('helpdesk_tickets')->cascadeOnDelete();
                $table->string('author', 8)->comment('client | team');
                $table->boolean('is_internal')->default(false)->comment('Note of the team, the client never sees it');
                $table->string('author_name', 190)->comment('The client sees only that it is the team');
                $table->text('body');
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('helpdesk_recipients')) {
            Schema::create('helpdesk_recipients', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('user_id')->unique();
                $table->foreign('user_id', 'fk_helpdesk_recipients_user_id')->references('id')->on('users')->cascadeOnDelete();
                $table->timestamps();
            });
        }
    }

    /** @description Removes the tables and the columns. */
    public function down(): void
    {
        Schema::dropIfExists('helpdesk_recipients');
        Schema::dropIfExists('helpdesk_messages');
        Schema::table('helpdesk_sessions', fn (Blueprint $table) => $table->dropConstrainedForeignId('ticket_id'));
        Schema::table('helpdesk_tickets', function (Blueprint $table) {
            $table->dropIndex(['resolved_at']);
            $table->dropColumn(['priority', 'resolved_at']);
        });
    }
};
