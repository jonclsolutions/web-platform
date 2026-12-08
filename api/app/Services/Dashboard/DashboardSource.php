<?php
/**
 * @file DashboardSource.php
 * @path app/Services/Dashboard/DashboardSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One source of a module dashboard (CoreDashboardController): the metrics over time
 * (the nodes and the chart of the dashboard, a metric optionally with its filter) and the
 * matters that need attention of one module.
 * The core has its own source (CoreDashboardSource); an application registers its source in its
 * manifest (AppManifest::dashboardSources()) - the core never names an application.
 * @usage Build the entries with the DashboardContext passed in - it checks the permissions of the
 *   signed-in user (a metric / item of a page the user may not open is left out) and returns them
 *   in the shape the admin expects (counts only, never personal details).
 * @dependencies DashboardContext
 */

namespace App\Services\Dashboard;

interface DashboardSource
{
    /**
     * @description Metrics over time the user may see, in the order of the nodes.
     * @param DashboardContext $dashboard Permission check and metric builder.
     * @return array<int, array<string, mixed>|null> Metrics built by DashboardContext::trend()
     *   (null entries - a metric the user may not see - are dropped).
     */
    public function trends(DashboardContext $dashboard): array;

    /**
     * @description Matters that need attention now (only those with at least one item).
     * @param DashboardContext $dashboard Permission check and item builder.
     * @return array<int, array<string, mixed>|null> Items built by DashboardContext::attention().
     */
    public function attention(DashboardContext $dashboard): array;
}
