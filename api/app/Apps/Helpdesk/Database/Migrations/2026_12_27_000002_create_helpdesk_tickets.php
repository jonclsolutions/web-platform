<?php
/**
 * @file 2026_12_27_000002_create_helpdesk_tickets.php
 * @path app/Apps/Helpdesk/Database/Migrations/2026_12_27_000002_create_helpdesk_tickets.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reports of the clients (tickets) and the entries to the public page /helpdesk
 *   (sessions): the support code, or a one-time link sent to a contact.
 * @security Only hashes of the link and of the session are stored; no IP address.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Creates the tables (each skipped when it exists). */
    public function up(): void
    {
        if (!Schema::hasTable('helpdesk_sessions')) {
            Schema::create('helpdesk_sessions', function (Blueprint $table) {
                $table->id();
                $table->string('source', 8)->comment('code | email');
                $table->foreignId('project_id')->nullable()->constrained('helpdesk_projects')->cascadeOnDelete()->comment('Of the code; null = the projects of the e-mail');
                $table->string('email', 190)->comment('Address for the answer');
                $table->string('lang', 8);
                $table->char('link_hash', 64)->nullable()->unique()->comment('One-time link not opened yet');
                $table->char('token_hash', 64)->nullable()->unique()->comment('Session cookie');
                $table->timestamp('expires_at')->index();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('helpdesk_tickets')) {
            Schema::create('helpdesk_tickets', function (Blueprint $table) {
                $table->id();
                $table->string('number', 16)->unique()->comment('HD-2026-0001');
                // a project with tickets is closed, not deleted
                $table->foreignId('project_id')->nullable()->constrained('helpdesk_projects')->restrictOnDelete()->comment('null = a general question of a contact');
                $table->string('source', 8)->comment('code | email');
                $table->boolean('is_verified')->comment('The address is a contact of the project');
                $table->string('type', 16)->comment('bug | question | mismatch | idea');
                $table->string('impact', 16)->nullable()->comment('blocked | limited | minor (bug and mismatch)');
                $table->string('status', 16)->default('new');
                $table->text('description');
                $table->string('reporter_name', 160);
                $table->string('reporter_email', 190);
                $table->string('place', 300)->nullable()->comment('Page or screen');
                $table->string('happened', 160)->nullable()->comment('When it happened or was noticed, as typed');
                $table->string('version', 60)->nullable();
                $table->string('browser', 300)->nullable();
                $table->string('lang', 8);
                $table->unsignedBigInteger('privacy_policy_version_id')->nullable()->comment('Privacy policy shown then');
                $table->timestamps();
                $table->index(['status', 'created_at']);
                $table->index('reporter_email');
            });
        }
    }

    /** @description Drops the tables. */
    public function down(): void
    {
        Schema::dropIfExists('helpdesk_tickets');
        Schema::dropIfExists('helpdesk_sessions');
    }
};
