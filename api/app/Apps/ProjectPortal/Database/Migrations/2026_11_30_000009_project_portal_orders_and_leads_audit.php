<?php
/**
 * @file 2026_11_30_000009_project_portal_orders_and_leads_audit.php
 * @path api/app/Apps/ProjectPortal/Database/Migrations/2026_11_30_000009_project_portal_orders_and_leads_audit.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Audit of the project portal admin (2026-11):
 *   - orders get an internal note of the team (`internal_note`) - what the client ordered stays as
 *     sent (PP-11);
 *   - leads whose order form was sent carried the text "Inquiry form submitted", which no list of
 *     states knew (empty select, failed save) → state `order_received` (PP-04);
 *   - orders without a lead carried the salesman text "Order without a lead" → null (PP-04);
 *   - the permission `project-portal-sales-orders-create` goes: only the client creates an order
 *     (PP-10). Its role / account assignments go with it (ON DELETE CASCADE, removed here also
 *     explicitly).
 * @note down() drops the note column and adds the permission back without assignments; the
 *   converted texts are not restored (they were not valid data).
 * @dependencies project_portal_sales_orders, project_portal_sales_leads, core_permissions,
 *   core_role_permissions, user_permissions
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Removed permission key. */
    private const REMOVED_PERMISSION = 'project-portal-sales-orders-create';

    /**
     * @description Adds the note, converts the texts and removes the permission.
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasTable('project_portal_sales_orders')) {
            if (!Schema::hasColumn('project_portal_sales_orders', 'internal_note')) {
                Schema::table('project_portal_sales_orders', function (Blueprint $table) {
                    $table->text('internal_note')->nullable()->after('order_description');
                });
            }
            DB::table('project_portal_sales_orders')->where('salesman_name', 'Order without a lead')->update(['salesman_name' => null]);
        }
        if (Schema::hasTable('project_portal_sales_leads')) {
            DB::table('project_portal_sales_leads')->where('status', 'Inquiry form submitted')->update(['status' => 'order_received']);
        }

        if (Schema::hasTable('core_permissions')) {
            $ids = DB::table('core_permissions')->where('permission_key', self::REMOVED_PERMISSION)->pluck('id');
            foreach (['core_role_permissions', 'user_permissions'] as $pivot) {
                if ($ids->isNotEmpty() && Schema::hasTable($pivot)) {
                    DB::table($pivot)->whereIn('permission_id', $ids)->delete();
                }
            }
            DB::table('core_permissions')->whereIn('id', $ids)->delete();
        }
    }

    /**
     * @description Drops the note and adds the permission back (without assignments).
     * @return void
     */
    public function down(): void
    {
        if (Schema::hasTable('project_portal_sales_orders') && Schema::hasColumn('project_portal_sales_orders', 'internal_note')) {
            Schema::table('project_portal_sales_orders', function (Blueprint $table) {
                $table->dropColumn('internal_note');
            });
        }
        if (Schema::hasTable('core_permissions') && !DB::table('core_permissions')->where('permission_key', self::REMOVED_PERMISSION)->exists()) {
            DB::table('core_permissions')->insert([
                'permission_key' => self::REMOVED_PERMISSION,
                'description'    => 'Create an order manually (internally by an administrator)',
                'module'         => 'project-portal',
            ]);
        }
    }
};
