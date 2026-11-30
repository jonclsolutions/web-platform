<?php

/**
 * @file InputRobustnessTest.php
 * @path api/tests/Apps/Web/Feature/InputRobustnessTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Regression tests of the website part of the security audit 2026-11-30 (R-01): the
 *   page size of the job applications and the inquiries is kept between 1 and 100 (text was a
 *   500, a huge number loaded the whole table), a list in the query is a 422.
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers), WebFixtures.
 */

namespace Tests\Apps\Web\Feature;

use Tests\Apps\Web\Support\WebFixtures;
use Tests\TestCase;

/**
 * @description Wrong-type input of the website API.
 */
class InputRobustnessTest extends TestCase
{
    use WebFixtures;

    /**
     * @description Page sizes and query lists of the two admin lists of the website.
     * @input Job applications per_page=abc / 100000; inquiries per_page=abc; search[]=x on both.
     * @output meta.per_page 15 / 100; 15; 422 search ×2.
     */
    public function test_page_size_and_query_lists(): void
    {
        $this->jobApplication();
        $this->rawRequest();
        $this->signIn($this->userWith(['web-job-applications-view', 'web-user-requests-view']));

        $this->getJson('/api/web/job_applications?per_page=abc')->assertOk()->assertJsonPath('meta.per_page', 15);
        $this->getJson('/api/web/job_applications?per_page=100000')->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->getJson('/api/web/raw_request_commissions?per_page=abc')->assertOk()->assertJsonPath('meta.per_page', 15);
        $this->getJson('/api/web/job_applications?search[]=x')->assertStatus(422)->assertJsonValidationErrors(['search']);
        $this->getJson('/api/web/raw_request_commissions?search[]=x')->assertStatus(422)->assertJsonValidationErrors(['search']);
    }
}
