<?php

/**
 * @file 2026_12_24_000001_encrypt_shop_payment_config.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_24_000001_encrypt_shop_payment_config.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The settings of the payment gateways (`shop_payment_methods.config`, with their
 *   secret keys) are stored encrypted by APP_KEY (cast `encrypted:array`) - a database dump or
 *   backup alone does not give access to the payments (shop audit 2026-12-24, S-01). The column
 *   loses its JSON check, an empty setting is NULL, existing settings are encrypted.
 * @note Repeatable: a value that is not JSON any more is already encrypted and stays.
 * @dependencies ShopPaymentMethod
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Changes the column and encrypts the stored settings.
     * @return void
     */
    public function up(): void
    {
        Schema::table('shop_payment_methods', function (Blueprint $table) {
            $table->longText('config')->nullable()->default(null)->comment('Settings of the payment gateway, encrypted (cast encrypted:array)')->change();
        });
        foreach (DB::table('shop_payment_methods')->whereNotNull('config')->pluck('config', 'id') as $id => $config) {
            $data = json_decode((string) $config, true);
            // An encrypted value is base64 text, not JSON.
            if ($config !== '' && json_last_error() !== JSON_ERROR_NONE) {
                continue;
            }
            DB::table('shop_payment_methods')->where('id', $id)->update([
                'config' => is_array($data) && $data !== [] ? Crypt::encryptString((string) json_encode($data)) : null,
            ]);
        }
    }

    /**
     * @description Decrypts the settings and gives the column its former shape.
     * @return void
     */
    public function down(): void
    {
        foreach (DB::table('shop_payment_methods')->pluck('config', 'id') as $id => $config) {
            json_decode((string) $config);
            if ($config !== null && $config !== '' && json_last_error() === JSON_ERROR_NONE) {
                continue;
            }
            DB::table('shop_payment_methods')->where('id', $id)->update([
                'config' => $config === null || $config === '' ? '{}' : Crypt::decryptString($config),
            ]);
        }
        Schema::table('shop_payment_methods', function (Blueprint $table) {
            $table->longText('config')->nullable(false)->default('{}')->comment('')->change();
        });
    }
};
