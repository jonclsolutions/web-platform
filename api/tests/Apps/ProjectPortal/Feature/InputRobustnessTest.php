<?php

/**
 * @file InputRobustnessTest.php
 * @path api/tests/Apps/ProjectPortal/Feature/InputRobustnessTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Regression tests of the project portal part of the security audit 2026-11-30
 *   (R-01): the page size of older messages is kept between 1 and 100 (a huge negative number
 *   overflowed to a float - 500), a number as the start of the estimated completion is a
 *   validation error (it crashed the date comparison of the end).
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema, account helpers), ProjectFixtures.
 */

namespace Tests\Apps\ProjectPortal\Feature;

use Tests\Apps\ProjectPortal\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * @description Wrong-type input of the project portal API.
 */
class InputRobustnessTest extends TestCase
{
    use ProjectFixtures;

    /**
     * @description Older messages of a thread with an out-of-range limit.
     * @input Thread with 3 messages; limit=-99999999999999999999, 0, 2.
     * @output 200 with 1, 1, 2 messages.
     */
    public function test_older_messages_limit_is_bounded(): void
    {
        $thread = $this->thread($this->project(), [], [['customer', 'a'], ['admin', 'b'], ['customer', 'c']]);
        $this->signIn($this->userWith(['project-portal-projects-view']));

        $url = "/api/project-portal/project-threads/{$thread->id}/messages";
        $this->getJson("{$url}?limit=-99999999999999999999")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("{$url}?limit=0")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("{$url}?limit=2")->assertOk()->assertJsonCount(2, 'data');
    }

    /**
     * @description A number as the start of the estimated completion is refused by its own rule.
     * @input POST project with estimated_completion_from 1e308 and a valid end.
     * @output 422 estimated_completion_from.
     */
    public function test_number_as_a_start_date(): void
    {
        $this->signIn($this->userWith(['project-portal-projects-create']));
        $this->postJson('/api/project-portal/projects', [
            'name' => 'Portal', 'visibility' => 'public', 'estimated_completion_from' => 1e308, 'estimated_completion_to' => '2026-12-01',
        ])->assertStatus(422)->assertJsonValidationErrors(['estimated_completion_from']);
    }
}
