<?php

/**
 * @file InputRobustnessTest.php
 * @path api/tests/Feature/Core/InputRobustnessTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Regression tests of the core part of the security audit 2026-11-30 (R-01): input of
 *   the wrong type is answered 4xx, never 500. A list in the query string is refused by
 *   RejectArrayQuery for public and signed-in routes alike (lists in the body stay for the
 *   validation); page sizes are kept between 1 and 100; ids of the social links are digits only;
 *   an id checked by `exists` must be a number.
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers).
 */

namespace Tests\Feature\Core;

use Tests\TestCase;

/**
 * @description Wrong-type input of the core API.
 */
class InputRobustnessTest extends TestCase
{
    /**
     * @description A list in the query string: 422 with the parameter names before any controller
     *   - public, signed-in, logs; a list in the body still reaches the validation of the request.
     * @input GET /api/languages?x[]=1; signed in: GET knowledge-base/search?q[]=x,
     *   knowledge-base?lang[a]=b; with core-logs-view GET core/logs?user_plain[]=x;
     *   POST forgot-password {email: [x]}.
     * @output 422 errors.x; 422 errors.q; 422; 422 errors.user_plain; 422 errors.email (validation).
     */
    public function test_lists_in_the_query_are_refused(): void
    {
        $this->getJson('/api/languages?x[]=1')->assertStatus(422)
            ->assertJsonPath('message', 'Query parameters must be single values.')->assertJsonValidationErrors(['x']);

        $this->signIn($this->user());
        $this->getJson('/api/knowledge-base/search?q[]=x')->assertStatus(422)->assertJsonValidationErrors(['q']);
        $this->getJson('/api/knowledge-base?lang[a]=b')->assertStatus(422);

        $this->signIn($this->userWith(['core-logs-view']));
        $this->getJson('/api/core/logs?user_plain[]=x')->assertStatus(422)->assertJsonValidationErrors(['user_plain']);

        $this->postJson('/api/forgot-password', ['email' => ['x']])->assertStatus(422)->assertJsonValidationErrors(['email']);
    }

    /**
     * @description Page size of the external links: text → default, huge → 100, plain value kept.
     * @input per_page=abc, 100000, 5.
     * @output meta.per_page 15, 100, 5.
     */
    public function test_page_size_is_bounded(): void
    {
        $this->signIn($this->userWith(['core-external-links-view']));
        $this->getJson('/api/core/external_links?per_page=abc')->assertOk()->assertJsonPath('meta.per_page', 15);
        $this->getJson('/api/core/external_links?per_page=100000')->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->getJson('/api/core/external_links?per_page=5')->assertOk()->assertJsonPath('meta.per_page', 5);
    }

    /**
     * @description Social link ids are 1-9 digits (the controller takes `int $id`); a document
     *   type id that is a list is a validation error.
     * @input Sysadmin: PUT social/abc, DELETE social/99999999999, POST social/abc;
     *   POST document-sections {document_type_id: [[1]]}.
     * @output 404 / 405 ×3 (no route, never the 500 of the int parameter); 422 document_type_id.
     */
    public function test_ids_of_the_wrong_type(): void
    {
        $this->signIn($this->sysadmin());
        // No route matches: 404, or 405 when the path matches a route of another method.
        foreach ([
            $this->putJson('/api/legal/config/social/abc', ['name' => 'x', 'url' => 'https://example.com']),
            $this->deleteJson('/api/legal/config/social/99999999999'),
            $this->postJson('/api/legal/config/social/abc', []),
        ] as $response) {
            $this->assertContains($response->status(), [404, 405]);
        }

        $this->postJson('/api/legal/document-sections', ['document_type_id' => [[1]]])
            ->assertStatus(422)->assertJsonValidationErrors(['document_type_id']);
    }
}
