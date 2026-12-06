<?php

/**
 * @file JsServersSchema.php
 * @path api/tests/Apps/JsServers/Support/JsServersSchema.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Test tables of the application "JS Servery" (SQLite mirror of its migrations).
 * @dependencies Tests\Support\TestSchema (audit log shape); run by TestSchema::create() while
 *   the application is in config/apps.php.
 */

namespace Tests\Apps\JsServers\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Support\TestSchema;

/**
 * @description Creates the tables of the application in the test database.
 */
final class JsServersSchema
{
    /**
     * @description Creates every table of the application.
     * @return void
     */
    public static function create(): void
    {
        TestSchema::auditLog('js_servers_logs');
        Schema::create('js_servers_servers', function (Blueprint $t) {
            \App\Support\Audit\Authorship::columns($t); // author of the record (issue #82)
            $t->id();
            $t->string('name', 120);
            $t->string('domain', 253)->unique();
            $t->text('note')->nullable();
            $t->string('report_id', 40)->unique();
            $t->text('secret');
            $t->timestamp('secret_rotated_at')->nullable();
            $t->boolean('is_blocked')->default(false);
            $t->timestamp('first_report_at')->nullable();
            $t->timestamp('blocked_at')->nullable();
            $t->timestamp('last_report_at')->nullable();
            $t->string('last_status', 8)->nullable();
            $t->string('last_version', 40)->nullable();
            $t->unsignedSmallInteger('last_failed')->default(0);
            $t->unsignedSmallInteger('last_warnings')->default(0);
            $t->timestamp('refused_at')->nullable();
            $t->string('refused_reason', 16)->nullable();
            $t->timestamps();
        });
        Schema::create('js_servers_reports', function (Blueprint $t) {
            $t->id();
            $t->foreignId('server_id')->constrained('js_servers_servers')->cascadeOnDelete();
            $t->char('nonce', 32);
            $t->timestamp('received_at')->index();
            $t->string('status', 8);
            $t->string('trigger', 16);
            $t->unsignedBigInteger('run_id');
            $t->timestamp('run_at')->nullable();
            $t->unsignedInteger('duration_ms')->default(0);
            $t->string('version', 40);
            $t->string('environment', 40);
            $t->json('checks');
            $t->unsignedSmallInteger('failed')->default(0);
            $t->unsignedSmallInteger('warnings')->default(0);
            $t->unique(['server_id', 'nonce']);
        });
        Schema::create('js_servers_recipients', function (Blueprint $t) {
            \App\Support\Audit\Authorship::columns($t); // author of the record (issue #82)
            $t->id();
            $t->unsignedInteger('user_id')->unique();
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('js_servers_alerts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('server_id')->unique();
            $t->string('name', 120);
            $t->string('domain', 253);
            $t->json('open');
            $t->json('resolved');
            $t->timestamps();
        });
    }
}
