<?php

/**
 * @file ShopPurchaseOrderController.php
 * @path app/Apps/Shop/Http/Controllers/ShopPurchaseOrderController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Orders at the suppliers (E-shop → Purchase orders): list, detail, goods to order, saving, receipt, closing.
 * @dependencies Purchasing, ShopPurchaseOrder, ListFilter, LogsActivity
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Http\Requests\ShopPurchaseOrder\SaveShopPurchaseOrderRequest;
use App\Apps\Shop\Http\Resources\ShopPurchaseOrderResource;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopPurchaseOrder;
use App\Apps\Shop\Models\ShopSupplier;
use App\Apps\Shop\Services\Purchasing;
use App\Apps\Shop\Support\WarehouseChoice;
use App\Http\Controllers\Controller;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Http\PerPage;
use App\Support\Http\RequestText;
use App\Traits\AppliesSafeSorting;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @description /api/shop/purchase-orders.
 */
class ShopPurchaseOrderController extends Controller
{
    use LogsActivity, AppliesSafeSorting;

    /**
     * @description Fields of the filter builder.
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'number'        => ListField::text('number'),
            'supplier_name' => ListField::text('supplier_name'),
            'status'        => ListField::choice('status', ShopPurchaseOrder::STATUSES),
            'expected_on'   => ListField::date('expected_on'),
            'created_at'    => ListField::date('created_at'),
        ];
    }

    /**
     * @description List of the orders, the newest first; preset `late` = the goods did not come by the expected day.
     * @param Request $request warehouse_id, search, conditions, sorting, paging, no_pagination (export).
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = ShopPurchaseOrder::query()->withTotals();
        if ($search = RequestText::of($request, 'search')) {
            $query->where(fn ($q) => collect(['number', 'supplier_name'])->each(fn ($column) => $q->orWhereRaw(Like::sql($column), [Like::pattern($search)])));
        }
        ListFilter::apply($query, $request, $this->filterFields());
        if ($request->input('preset') === 'late') {
            $query->late();
        }
        WarehouseChoice::narrow($query, $request);
        $this->applySorting($query, $request, 'id', 'desc');

        return $request->boolean('no_pagination')
            ? $this->respond(ShopPurchaseOrderResource::collection($query->get()))
            : $this->respondPaginated($query->paginate(PerPage::of($request)), ShopPurchaseOrderResource::class);
    }

    /**
     * @description An order with its goods and the contact of the supplier.
     * @param int|string $id Id.
     * @return JsonResponse 200 | 404.
     */
    public function show($id): JsonResponse
    {
        return $this->respond(new ShopPurchaseOrderResource(ShopPurchaseOrder::withTotals()->with(['supplier', 'warehouse', 'items' => fn ($query) => $query->orderBy('id')])->findOrFail($id)));
    }

    /**
     * @description Suppliers goods can be ordered at (id and name - the permission for the suppliers is not needed).
     * @return JsonResponse
     */
    public function suppliers(): JsonResponse
    {
        return $this->respond(ShopSupplier::where('is_active', true)->orderBy('name')->get(['id', 'name']));
    }

    /**
     * @description Goods that can be ordered at a supplier with the proposed pieces (Purchasing::goods()).
     * @param Request $request {supplier_id}.
     * @return JsonResponse 200 | 422.
     */
    public function goods(Request $request): JsonResponse
    {
        return $this->respond(Purchasing::goods((int) $request->validate(['supplier_id' => 'required|integer|exists:shop_suppliers,id'])['supplier_id']));
    }

    /**
     * @description A new order.
     * @param SaveShopPurchaseOrderRequest $request Values.
     * @return JsonResponse 201 | 422.
     */
    public function store(SaveShopPurchaseOrderRequest $request): JsonResponse
    {
        $order = Purchasing::save(null, $request->validated());
        $this->log($request, 'create', "Created purchase order {$order->number} ({$order->status}).", $order);

        return $this->show($order->id)->setStatusCode(201);
    }

    /**
     * @description Changes an order, or sends it (`ordered`).
     * @param SaveShopPurchaseOrderRequest $request Values.
     * @param int|string $id Id.
     * @return JsonResponse 200 | 404 | 422 closed.
     */
    public function update(SaveShopPurchaseOrderRequest $request, $id): JsonResponse
    {
        $order = Purchasing::save(ShopPurchaseOrder::findOrFail($id), $request->validated());
        $this->log($request, 'update', "Updated purchase order {$order->number} ({$order->status}).", $order);

        return $this->show($id);
    }

    /**
     * @description Receives goods to the stock (Purchasing::receive()).
     * @param Request $request {items: [{id, pieces, unit_cost?}], document?, update_cost?}.
     * @param int|string $id Id.
     * @return JsonResponse 200 | 404 | 409 more pieces than ordered (SHOP_PURCHASE_OVER) | 422.
     */
    public function receive(Request $request, $id): JsonResponse
    {
        $data = $request->validate([
            'items'             => 'required|array|min:1|max:200',
            'items.*.id'        => 'required|integer|distinct',
            'items.*.pieces'    => 'required|integer|between:1,100000',
            'items.*.unit_cost' => 'nullable|numeric|min:0|max:9999999',
            'document'          => 'nullable|string|max:100',
            'update_cost'       => 'sometimes|boolean',
            'over_confirmed'    => 'sometimes|boolean',
        ]);
        $order = ShopPurchaseOrder::findOrFail($id);
        $over = $request->boolean('over_confirmed') ? [] : Purchasing::overOrdered($order, $data['items']);
        if ($over) {
            // More may really come, but one digit too many would sell goods that do not exist.
            return response()->json(['message' => 'More pieces than ordered. Confirm that they really came.', 'error_code' => 'SHOP_PURCHASE_OVER', 'items' => $over], 409);
        }
        $pieces = Purchasing::receive($order, $data);
        $this->log($request, 'update', "Received {$pieces} pcs of purchase order {$order->number}.", $order);

        return $this->show($id);
    }

    /**
     * @description Closes an order - nothing more will come.
     * @param Request $request Request.
     * @param int|string $id Id.
     * @return JsonResponse 200 | 404 | 422.
     */
    public function close(Request $request, $id): JsonResponse
    {
        $order = Purchasing::close(ShopPurchaseOrder::findOrFail($id));
        $this->log($request, 'update', "Closed purchase order {$order->number} ({$order->status}).", $order);

        return $this->show($id);
    }

    /**
     * @description Deletes a draft.
     * @param Request $request Request.
     * @param int|string $id Id.
     * @return JsonResponse 200 | 404 | 422 sent already.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $order = ShopPurchaseOrder::findOrFail($id);
        Purchasing::delete($order);
        $this->log($request, 'hard_delete', "Deleted the draft of purchase order {$order->number}.", $order);

        return $this->respond(['id' => $order->id]);
    }

    /**
     * @description Row of the e-shop log.
     * @param Request $request Request.
     * @param string $event Event.
     * @param string $text Text.
     * @param ShopPurchaseOrder $order The order.
     * @return void
     */
    private function log(Request $request, string $event, string $text, ShopPurchaseOrder $order): void
    {
        $this->logAction($request, ShopLog::class, $event, 'ShopPurchaseOrder', $text, $order->id, 'ShopPurchaseOrder');
    }
}
