<?php
/**
 * @file 2026_12_27_000001_create_helpdesk_projects.php
 * @path app/Apps/Helpdesk/Database/Migrations/2026_12_27_000001_create_helpdesk_projects.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Projects of the clients the Helpdesk takes reports for, and the people who may report.
 *   A project never needs a server: its support code works from the start, the key of the button
 *   ("Nahlásit chybu" in the administration of the client) is optional.
 * @dependencies Authorship.
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Creates the tables (each skipped when it exists). */
    public function up(): void
    {
        if (!Schema::hasTable('helpdesk_projects')) {
            Schema::create('helpdesk_projects', function (Blueprint $table) {
                $table->id();
                $table->char('public_id', 28)->unique()->comment('hdp_ + 24 hex - permanent, names the project in the key');
                $table->string('name', 160);
                $table->string('client', 160)->comment('Company or person of the client');
                $table->string('type', 16)->default('web')->comment('web | admin | mobile | desktop | other');
                $table->string('domain', 253)->nullable();
                $table->text('support_code')->comment('Encrypted (APP_KEY)');
                $table->char('support_code_hash', 64)->unique()->comment('HMAC of the code (APP_KEY) - the lookup');
                $table->timestamp('support_code_changed_at')->nullable();
                $table->text('secret')->nullable()->comment('Key of the button, encrypted; null = reports only with the code / e-mail');
                $table->timestamp('secret_changed_at')->nullable();
                $table->timestamp('secret_used_at')->nullable()->comment('Last use of the button');
                $table->text('note')->nullable()->comment('Internal note of the team');
                $table->boolean('is_closed')->default(false)->comment('Takes no new reports');
                $table->timestamp('closed_at')->nullable();
                Authorship::columns($table);
                $table->timestamps();
                $table->index(['is_closed', 'name']);
            });
        }
        if (!Schema::hasTable('helpdesk_contacts')) {
            Schema::create('helpdesk_contacts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('project_id')->constrained('helpdesk_projects')->cascadeOnDelete();
                $table->string('name', 160);
                $table->string('email', 190)->comment('Lower case');
                $table->timestamps();
                $table->unique(['project_id', 'email']);
                $table->index('email');
            });
        }
    }

    /** @description Drops the tables. */
    public function down(): void
    {
        Schema::dropIfExists('helpdesk_contacts');
        Schema::dropIfExists('helpdesk_projects');
    }
};
