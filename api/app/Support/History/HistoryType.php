<?php
/**
 * @file HistoryType.php
 * @path app/Support/History/HistoryType.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One type of the history of records (issue #82): a model whose changes are kept in
 *   `core_record_history`. A **record** has its own history (the "History" button of its detail in
 *   the admin) and says who may read it - the same rule as its detail. A **part** of a record
 *   (an item of an order, a variant of a product, a checkpoint of a project, an attachment) has no
 *   history of its own: its changes are written into the history of the record it belongs to
 *   (HasHistory::historyParent()).
 * @usage `'shop_order' => HistoryType::record(ShopOrder::class, 'shop-orders-view')`,
 *   `'shop_order_item' => HistoryType::part(ShopOrderItem::class)` - in RecordHistory::coreTypes()
 *   or AppManifest::historyModels() of an application.
 * @dependencies RecordHistory (registry), CoreRecordHistoryController (reading rule).
 */

namespace App\Support\History;

use Closure;

final class HistoryType
{
    /**
     * @param class-string<\Illuminate\Database\Eloquent\Model> $model Model of the type.
     * @param bool $record A record with its own history (false = a part of a record).
     * @param string|null $permission Permissions that may read the history, `a|b` = any of them
     *   (null = only the sysadmin); the sysadmin always may.
     * @param bool $self The signed-in account may read the history of itself (user accounts).
     * @param Closure|null $scope `fn (Builder $query, Request $request): void` - limits the records
     *   one may read like their detail does (e.g. only own records).
     * @param array<string, string> $restricted Fields whose values only some readers see, as in the
     *   detail (`field => permission`, the sysadmin always) - the others read only THAT they changed.
     */
    private function __construct(
        public readonly string $model,
        public readonly bool $record,
        public readonly ?string $permission = null,
        public readonly bool $self = false,
        public readonly ?Closure $scope = null,
        public readonly array $restricted = [],
    ) {}

    /**
     * @description A record with its own history - read under the same rule as its detail.
     * @param class-string<\Illuminate\Database\Eloquent\Model> $model Model.
     * @param string|null $permission Permissions of its detail (`a|b`), null = only the sysadmin.
     * @param Closure|null $scope Limit of the readable records (as the detail has it).
     * @param bool $self The account may read the history of itself.
     * @param array<string, string> $restricted Fields with values for some readers only (`field => permission`).
     * @return self
     */
    public static function record(string $model, ?string $permission, ?Closure $scope = null, bool $self = false, array $restricted = []): self
    {
        return new self($model, true, $permission, $self, $scope, $restricted);
    }

    /**
     * @description A part of a record - its changes go into the history of the record.
     * @param class-string<\Illuminate\Database\Eloquent\Model> $model Model.
     * @param array<string, string> $restricted Fields with values for some readers only (`field => permission`).
     * @return self
     */
    public static function part(string $model, array $restricted = []): self
    {
        return new self($model, false, restricted: $restricted);
    }
}
