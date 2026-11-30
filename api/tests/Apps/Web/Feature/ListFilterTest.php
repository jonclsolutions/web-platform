<?php

/**
 * @file ListFilterTest.php
 * @path api/tests/Apps/Web/Feature/ListFilterTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Conditions of the filter builder (ListFilter, filter audit 2026-11-30) on the lists
 *   of the website: every declared field with every operator, and the pilot case of the builder -
 *   inquiries done OR cancelled AND of high priority.
 * @dependencies
 * - Tests\TestCase, WebFixtures, Tests\Support\ChecksListFilters.
 */

namespace Tests\Apps\Web\Feature;

use App\Apps\Web\Http\Controllers\WebJobApplicationController;
use App\Apps\Web\Http\Controllers\WebLogController;
use App\Apps\Web\Http\Controllers\WebRawRequestCommissionController;
use Tests\Apps\Web\Support\WebFixtures;
use Tests\Support\ChecksListFilters;
use Tests\TestCase;

/**
 * @description Conditions of the filter builder on the website lists.
 */
class ListFilterTest extends TestCase
{
    use WebFixtures;
    use ChecksListFilters;

    /**
     * @description Every field of the website lists with every operator answers 200; the fields of
     *   the admin pages are declared.
     * @input Sysadmin; one inquiry, one job application.
     * @output 200 for every field × operator.
     */
    public function test_every_field_of_the_web_lists(): void
    {
        $this->signIn($this->sysadmin());
        $this->rawRequest();
        $this->jobApplication();

        $this->assertEveryListCondition('/api/web/raw_request_commissions', WebRawRequestCommissionController::class, ['id', 'thema', 'contact_email', 'status', 'priority', 'created_at']);
        $this->assertEveryListCondition('/api/web/job_applications', WebJobApplicationController::class, ['id', 'first_name', 'last_name', 'email', 'position_name', 'state', 'created_at']);
        $this->assertEveryListCondition('/api/web/logs', WebLogController::class, ['id', 'event_type', 'user_plain', 'origin', 'created_at']);
    }

    /**
     * @description The pilot case: state done OR cancelled, AND priority not low.
     * @input Inquiries done/high, cancelled/neutral, done/low, new/high.
     * @output The first two.
     */
    public function test_two_states_and_a_priority(): void
    {
        $this->signIn($this->sysadmin());
        $a = $this->rawRequest(['status' => 'done', 'priority' => 'high']);
        $b = $this->rawRequest(['status' => 'cancelled', 'priority' => 'neutral']);
        $this->rawRequest(['status' => 'done', 'priority' => 'low']);
        $this->rawRequest(['status' => 'new', 'priority' => 'high']);

        $ids = $this->getJson($this->withConditions('/api/web/raw_request_commissions', [
            ['status', 'eq', 'done'], ['status', 'eq', 'cancelled'], ['priority', 'ne', 'low'],
        ]))->assertOk()->json('data.*.id');
        sort($ids);
        $this->assertSame([$a->id, $b->id], $ids);
    }
}
