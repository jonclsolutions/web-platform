<?php

/**
 * @file PublicHardeningTest.php
 * @path api/tests/Feature/Other/PublicHardeningTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the hardening of the public API (audit of the public part
 *   2026-11): the shared per-IP limit of the public reads (VP-11), values of a wrong type sent to
 *   code that reads them before the validation never end in a 500 (VP-28), the one phone rule of
 *   the forms (VP-07).
 * @dependencies
 * - Tests\TestCase, App\Rules\PhoneNumber.
 */

namespace Tests\Feature\Other;

use App\Rules\PhoneNumber;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * @description Public endpoints of the core.
 */
class PublicHardeningTest extends TestCase
{
    /**
     * @description Languages, translations, the legal documents and the page titles share one
     *   per-IP bucket of 600 requests a minute (the applications add their public reads, e.g. the
     *   status of the website - only routes of the core here, so the test runs without them).
     * @input GET languages, translations/web/cz (any module - the limit comes first),
     *   public/legal/config, public/legal/gdpr, public/legal/page-titles from one address.
     * @output Each answer carries X-RateLimit-Limit 600 and the remaining count goes down across
     *   the routes.
     */
    public function test_public_reads_share_one_limit(): void
    {
        $remaining = [];
        foreach (['/api/languages', '/api/translations/web/cz', '/api/public/legal/config', '/api/public/legal/gdpr', '/api/public/legal/page-titles'] as $url) {
            $response = $this->getJson($url);
            $this->assertSame('600', $response->headers->get('X-RateLimit-Limit'), $url);
            $remaining[] = (int) $response->headers->get('X-RateLimit-Remaining');
        }
        $this->assertSame([599, 598, 597, 596, 595], $remaining);
    }

    /**
     * @description An array where a text is expected is a validation error - never a 500 (the
     *   login limiter reads the body before any validation; a list in the query is refused by
     *   RejectArrayQuery since the audit 2026-11-30, R-01).
     * @input POST login {email: ['a']}; GET public/legal/gdpr?lang[]=x.
     * @output 422; 422 - not 500.
     */
    public function test_arrays_never_end_in_a_server_error(): void
    {
        $this->postJson('/api/login', ['email' => ['a'], 'password' => 'x'])->assertStatus(422);
        $this->getJson('/api/public/legal/gdpr?lang[]=x')->assertStatus(422);
    }

    /**
     * @description The phone rule accepts the usual ways of writing a number and refuses the rest.
     * @input Valid: '+420 777 123 456', '00420 777 123 456', '777123456', '(02) 1234-5678';
     *   invalid: 'abc', '12345', '+420 777 123 456 789 012', '777-123-456 ext. 5', 31 characters of 6 digits.
     * @output passes / fails accordingly.
     */
    public function test_phone_rule(): void
    {
        $check = fn (string $value) => Validator::make(['phone' => $value], ['phone' => [new PhoneNumber()]])->passes();
        foreach (['+420 777 123 456', '00420 777 123 456', '777123456', '(02) 1234-5678'] as $valid) {
            $this->assertTrue($check($valid), $valid);
        }
        foreach (['abc', '12345', '+420 777 123 456 789 012', '777-123-456 ext. 5', '1' . str_repeat(' ', 25) . '23456'] as $invalid) {
            $this->assertFalse($check($invalid), $invalid);
        }
        $this->assertFalse(Validator::make(['phone' => ['777123456']], ['phone' => [new PhoneNumber()]])->passes());
    }
}
