<?php

/**
 * @file ListFilterTest.php
 * @path api/tests/Apps/ProjectPortal/Feature/ListFilterTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Conditions of the filter builder (ListFilter, filter audit 2026-11-30) on the lists
 *   of the project portal: every declared field with every operator, projects by the name (the
 *   old filter sent it, the API ignored it - A-01) and by the assigned administrator.
 * @dependencies
 * - Tests\TestCase, ProjectFixtures, Tests\Support\ChecksListFilters.
 */

namespace Tests\Apps\ProjectPortal\Feature;

use App\Apps\ProjectPortal\Http\Controllers\ProjectController;
use App\Apps\ProjectPortal\Http\Controllers\ProjectPortalLogController;
use App\Apps\ProjectPortal\Http\Controllers\SalesLeadController;
use App\Apps\ProjectPortal\Http\Controllers\SalesOrderController;
use Tests\Apps\ProjectPortal\Support\ProjectFixtures;
use Tests\Support\ChecksListFilters;
use Tests\TestCase;

/**
 * @description Conditions of the filter builder on the project portal lists.
 */
class ListFilterTest extends TestCase
{
    use ProjectFixtures;
    use ChecksListFilters;

    /**
     * @description Every field of the portal lists with every operator answers 200; the fields of
     *   the admin pages are declared.
     * @input Sysadmin; one project, lead and order.
     * @output 200 for every field × operator.
     */
    public function test_every_field_of_the_portal_lists(): void
    {
        $this->signIn($this->sysadmin());
        $this->project();
        $this->lead();
        $this->salesOrder();

        $this->assertEveryListCondition('/api/project-portal/projects', ProjectController::class, ['id', 'name', 'visibility', 'status', 'platform', 'assignee_id']);
        $this->assertEveryListCondition('/api/project-portal/sales_leads', SalesLeadController::class, ['id', 'subject_name', 'status', 'priority', 'salesman_name']);
        $this->assertEveryListCondition('/api/project-portal/sales_orders', SalesOrderController::class, ['id', 'client_name', 'salesman_name', 'ico']);
        $this->assertEveryListCondition('/api/project-portal/logs', ProjectPortalLogController::class, ['id', 'event_type', 'user_plain', 'origin', 'created_at']);
    }

    /**
     * @description Projects by name and by the assigned administrator (one of two).
     * @input Projects Alfa (Jan), Beta (Eva), Gama (nobody).
     * @output name contains "alf" → Alfa; assigned = Jan OR Eva → Alfa, Beta.
     */
    public function test_projects_by_name_and_assignee(): void
    {
        $this->signIn($this->sysadmin());
        $jan = $this->user();
        $eva = $this->user();
        $this->project(['name' => 'Alfa', 'assignee_id' => $jan->id]);
        $this->project(['name' => 'Beta', 'assignee_id' => $eva->id]);
        $this->project(['name' => 'Gama']);

        $this->assertSame(['Alfa'], $this->getJson($this->withConditions('/api/project-portal/projects', [['name', 'contains', 'alf']]))->assertOk()->json('data.*.name'));
        $names = $this->getJson($this->withConditions('/api/project-portal/projects', [['assignee_id', 'eq', (string) $jan->id], ['assignee_id', 'eq', (string) $eva->id]]))->assertOk()->json('data.*.name');
        sort($names);
        $this->assertSame(['Alfa', 'Beta'], $names);
    }

    /**
     * @description A column of a date only (last contact) compares the day as it is - no zone, no
     *   range (issue #86); the zone of the browser does not move it.
     * @input Leads A (last contact 2026-11-02), B (2026-11-03); = 3. 11. with X-Timezone
     *   America/New_York; < 3. 11.; ≥ 3. 11.
     * @output [B]; [A]; [B].
     */
    public function test_days_of_date_columns_as_they_are(): void
    {
        $this->signIn($this->sysadmin());
        $this->lead(['subject_name' => 'A', 'last_contact_date' => '2026-11-02']);
        $this->lead(['subject_name' => 'B', 'last_contact_date' => '2026-11-03']);
        $names = fn (array $c, array $headers = []) => $this->getJson($this->withConditions('/api/project-portal/sales_leads', $c), $headers)->assertOk()->json('data.*.subject_name');

        $this->assertSame(['B'], $names([['last_contact_date', 'eq', '2026-11-03']], ['X-Timezone' => 'America/New_York']));
        $this->assertSame(['A'], $names([['last_contact_date', 'lt', '2026-11-03']]));
        $this->assertSame(['B'], $names([['last_contact_date', 'gte', '2026-11-03']]));
    }
}
