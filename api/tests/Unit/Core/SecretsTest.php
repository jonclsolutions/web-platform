<?php

/**
 * @file SecretsTest.php
 * @path api/tests/Unit/Core/SecretsTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The rule of secret names and values for the audit logs and the history of records
 *   (App\Support\Audit\Secrets) and its use by ModelChanges, LogsActivity and RecordHistory on a
 *   structured value.
 * @dependencies Secrets, ModelChanges, RecordHistory (through a saved core record).
 */

namespace Tests\Unit\Core;

use App\Models\Core\CoreLog;
use App\Models\Core\CoreRole;
use App\Support\Audit\ModelChanges;
use App\Support\Audit\Secrets;
use App\Traits\LogsActivity;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * @description App\Support\Audit\Secrets.
 */
class SecretsTest extends TestCase
{
    /**
     * @description Names of secrets are recognised in every spelling, ordinary names are not.
     * @input password, API_KEY, merchant-key, webhookSecret, access_token; name, keyword, sort_key, author.
     * @output true for the first five; false for the rest.
     */
    public function test_names(): void
    {
        foreach (['user_password', 'API_KEY', 'merchant-key', 'webhookSecret', 'access_token', 'credentials', 'apikey'] as $name) {
            $this->assertTrue(Secrets::isName($name), $name);
        }
        foreach (['name', 'keyword', 'sort_key', 'author', 'code'] as $name) {
            $this->assertFalse(Secrets::isName($name), $name);
        }
        $this->assertSame([true, true, false], [Secrets::isCast('encrypted:array'), Secrets::isCast('hashed'), Secrets::isCast('array')]);
    }

    /**
     * @description Nested secrets are masked on every level, empty ones and other values stay; a text
     *   that is not structured (or has no secret) stays byte for byte.
     * @input Array with api_key in a nested list; JSON of it; '{"a": 1}', '{broken', 'plain', null, 5.
     * @output masked values; masked JSON; the rest unchanged.
     */
    public function test_nested_values(): void
    {
        $data = ['mode' => 'live', 'items' => [['api_key' => 'sk', 'label' => 'A']], 'token' => '', 'secret' => ['x' => 1]];
        $masked = ['mode' => 'live', 'items' => [['api_key' => ModelChanges::MASK, 'label' => 'A']], 'token' => '', 'secret' => ModelChanges::MASK];
        $this->assertSame($masked, Secrets::mask($data));
        $this->assertSame($masked, json_decode(Secrets::maskJson(json_encode($data)), true));
        foreach (['{"a": 1}', '{broken', '"text"', 'plain', '', null, 5] as $value) {
            $this->assertSame($value, Secrets::maskJson($value));
        }
    }

    /**
     * @description A log row keeps no nested secret, neither in the copy of the request nor in the
     *   data changes.
     * @input Model change with meta {"api_key": "sk_1", "mode": "live"}; request with settings.private_key.
     * @output Row without "sk_1" / "pk_2"; the mode kept, the value [masked].
     */
    public function test_log_row_masks_nested_secrets(): void
    {
        app(ModelChanges::class)->flush();
        $model = new CoreRole();
        $model->setRawAttributes(['meta' => '{"api_key":"sk_1","mode":"live"}']);
        app(ModelChanges::class)->record('created', $model);
        $logger = new class {
            use LogsActivity;

            /** Exposes logAction() to the test. */
            public function write(...$args): void
            {
                $this->logAction(...$args);
            }
        };
        $logger->write(Request::create('/x', 'POST', ['settings' => ['private_key' => 'pk_2', 'mode' => 'live']]), CoreLog::class, 'update', 'Role', 'Saved', 1, 'Role');

        $context = CoreLog::sole()->context_data;
        $this->assertSame(['mode' => 'live'], $context['settings']);
        $this->assertSame('{"api_key":"[masked]","mode":"live"}', $context['changes'][0]['values']['meta']);
    }
}
