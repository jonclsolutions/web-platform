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
            $t->id();
            $t->string('name', 120);
            $t->string('domain', 253)->unique();
            $t->string('report_id', 40)->unique();
            $t->text('secret');
            $t->timestamp('secret_rotated_at')->nullable();
            $t->boolean('is_blocked')->default(false);
            $t->timestamp('last_report_at')->nullable();
            $t->string('last_status', 8)->nullable();
            $t->string('last_version', 40)->nullable();
            $t->unsignedSmallInteger('last_failed')->default(0);
            $t->unsignedSmallInteger('last_warnings')->default(0);
            $t->timestamps();
        });
    }
}
