<?php

/**
 * @file ShopStockController.php
 * @path app/Apps/Shop/Http/Controllers/ShopStockController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Stock in the administration: the overview of what is for sale, set aside for orders and in the
 *   warehouse, the book of movements, and movements entered by hand (receipt, correction, write-off).
 * @note Movements cannot be edited or deleted - a mistake is corrected by another movement.
 * @dependencies StockOverview, Stock, ShopStockMovement, ListFilter
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Http\Requests\ShopStock\StoreStockMovementsRequest;
use App\Apps\Shop\Http\Requests\ShopStock\TransferStockRequest;
use App\Apps\Shop\Http\Resources\ShopStockMovementResource;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductPrice;
use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Services\StockOverview;
use App\Apps\Shop\Support\PurchasePrices;
use App\Apps\Shop\Support\InsufficientStockException;
use App\Apps\Shop\Support\Refusal;
use App\Apps\Shop\Support\Stock;
use App\Apps\Shop\Support\WarehouseAccess;
use App\Apps\Shop\Support\WarehouseChoice;
use App\Http\Controllers\Controller;
use App\Support\Database\Like;
use App\Apps\Shop\Support\WordSearch;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Http\PerPage;
use App\Support\Http\RequestText;
use App\Traits\AppliesSafeSorting;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * @description /api/shop/stock and /api/shop/stock/movements.
 */
class ShopStockController extends Controller
{
    use LogsActivity, AppliesSafeSorting;

    /** @description Sortable keys of the overview (names of the select, never input). */
    private const SORTABLE = ['product_name', 'sku', 'available', 'reserved'];

    /** @description Movements shown with an item. */
    private const LAST_MOVEMENTS = 20;

    /**
     * @description Overview of the stock; preset `low_stock` = goods on sale to be ordered.
     * @param Request $request warehouse_id (only the goods of one place; the main one shows everything), search (word by word), code (exactly this EAN or SKU - a scanner), conditions, sorting, paging, no_pagination (export),
     *   purpose = receipt (the goods are chosen from the whole catalogue) | transfer (also a place of somebody else for who may move goods anywhere).
     * @return JsonResponse Rows of row().
     */
    public function index(Request $request): JsonResponse
    {
        $purpose = $request->input('purpose');
        $warehouse = WarehouseChoice::of($request, $purpose === 'transfer' && WarehouseAccess::movesAnywhere($request));
        $query = StockOverview::query($warehouse);
        // A receipt also brings goods the place has never had.
        if ($warehouse && $purpose !== 'receipt') {
            StockOverview::present($query, $warehouse);
        }
        WordSearch::apply($query, RequestText::of($request, 'search'), function ($places, string $word) {
            foreach (['shop_products.name', 'shop_products.sku', 'shop_products.ean', 'v.variant_name', 'v.sku_variant', 'v.ean'] as $column) {
                $places->orWhereRaw(Like::sql($column), [Like::pattern($word)]);
            }
        });
        if ($code = trim(RequestText::of($request, 'code'))) {
            StockOverview::withCode($query, $code);
        }
        ListFilter::apply($query, $request, [
            'product_name' => ListField::text('shop_products.name'),
            'available'    => ListField::number(null, fn ($q, string $op, array $values) => self::compare($q, StockOverview::available($warehouse), $op, $values)),
            'supplier_id'  => ListField::choice('shop_products.supplier_id'),
            'is_active'    => ListField::choice('shop_products.is_active', ['1', '0']),
        ]);
        if ($request->input('preset') === 'low_stock' || $request->boolean('low_stock')) {
            StockOverview::low($query);
        }
        $column = in_array($request->input('sort_by'), self::SORTABLE, true) ? $request->input('sort_by') : 'product_name';
        $query->orderBy($column, strtolower((string) $request->input('sort_direction')) === 'desc' ? 'desc' : 'asc')
            ->orderBy('shop_products.id')->orderBy('v.id');

        if ($request->boolean('no_pagination')) {
            return $this->respond($query->get()->map(self::row(...)));
        }
        $page = $query->paginate(PerPage::of($request));

        return $this->respond($page->getCollection()->map(self::row(...)), 200, [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]);
    }

    /**
     * @description One item with its last movements and, in an e-shop with more warehouses, with what lies in each of them.
     * @param Request $request {product_id, variant_id?}.
     * @return JsonResponse 200 {row, places: [{id, name, available, reserved}], movements} | 404.
     */
    public function item(Request $request): JsonResponse
    {
        $data = $request->validate(['product_id' => 'required|integer', 'variant_id' => 'nullable|integer']);
        $variantId = empty($data['variant_id']) ? null : (int) $data['variant_id'];
        $mine = WarehouseAccess::references($request);
        // An account of some warehouses sees the pieces and the movements of the first (or the chosen) one of them.
        $place = $mine === null ? false : WarehouseChoice::of($request);
        $row = StockOverview::row((int) $data['product_id'], $variantId, $place) ?? abort(404);

        return $this->respond([
            'row'       => self::row($row),
            'places'    => $this->placesOf($request, $row),
            'movements' => ShopStockMovementResource::collection($this->withOrders()->where('product_id', $row->product_id)
                ->where('variant_id', $variantId)->when($mine !== null, fn ($query) => WarehouseChoice::narrow($query, $request, 'shop_stock_movements.warehouse_id'))->orderByDesc('shop_stock_movements.id')->limit(self::LAST_MOVEMENTS)->get()),
        ]);
    }

    /**
     * @description The book of movements, the newest first.
     * @param Request $request warehouse_id, search, conditions, sorting, paging, no_pagination (export).
     * @return JsonResponse
     */
    public function movements(Request $request): JsonResponse
    {
        $query = $this->withOrders();
        if ($search = RequestText::of($request, 'search')) {
            $query->where(fn ($q) => collect(['shop_stock_movements.product_name', 'shop_stock_movements.variant_name', 'shop_stock_movements.sku', 'shop_stock_movements.document', 'shop_stock_movements.note', 'o.order_number'])
                ->each(fn ($column) => $q->orWhereRaw(Like::sql($column), [Like::pattern($search)])));
        }
        WarehouseChoice::narrow($query, $request, 'shop_stock_movements.warehouse_id');
        ListFilter::apply($query, $request, [
            'product_name' => ListField::text('shop_stock_movements.product_name'),
            'sku'          => ListField::text('shop_stock_movements.sku'),
            'product_id'   => ListField::number('shop_stock_movements.product_id'),
            'reason'       => ListField::choice('shop_stock_movements.reason', ShopStockMovement::REASONS),
            'pieces'       => ListField::number('shop_stock_movements.pieces'),
            'document'     => ListField::text('shop_stock_movements.document'),
            'order_number' => ListField::text('o.order_number'),
            'created_at'   => ListField::date('shop_stock_movements.created_at'),
        ]);
        $this->applySorting($query, $request, 'id', 'desc');
        $query->orderByDesc('shop_stock_movements.id');

        return $request->boolean('no_pagination')
            ? $this->respond(ShopStockMovementResource::collection($query->get()))
            : $this->respondPaginated($query->paginate(PerPage::of($request)), ShopStockMovementResource::class);
    }

    /**
     * @description Enters a receipt, a correction or a write-off - all items or none.
     * @param StoreStockMovementsRequest $request {reason, warehouse_id? (the main one), items, document?, note?, update_cost?}.
     * @return JsonResponse 201 the movements | 422 unknown goods, not enough pieces.
     */
    public function store(StoreStockMovementsRequest $request): JsonResponse
    {
        $data = $request->validated();
        $sign = in_array($data['reason'], [ShopStockMovement::DAMAGE, ShopStockMovement::LOSS], true) ? -1 : 1;

        try {
            $movements = DB::transaction(function () use ($data, $sign, $request) {
                $created = [];
                $warehouse = ShopWarehouse::referenceOf($data['warehouse_id'] ?? null);
                // Always in the same order - two receipts of the same goods cannot block each other.
                $items = collect($data['items'])->map(fn (array $item, int $i) => $item + ['index' => $i])->sortBy([['product_id', 'asc'], ['variant_id', 'asc']]);
                foreach ($items as $item) {
                    $variantId = empty($item['variant_id']) ? null : (int) $item['variant_id'];
                    if (!StockOverview::row((int) $item['product_id'], $variantId)) {
                        throw Refusal::because('SHOP_GOODS_UNKNOWN', "items.{$item['index']}.product_id", 'Unknown goods, or a product sold only by its variants.');
                    }
                    $cost = $data['reason'] === ShopStockMovement::RECEIPT && PurchasePrices::visibleTo($request) ? ($item['unit_cost'] ?? null) : null;
                    $created[] = Stock::change((int) $item['product_id'], $variantId, $sign * (int) $item['pieces'], $data['reason'],
                        ['warehouse_id' => $warehouse, 'unit_cost' => $cost, 'document' => $data['document'] ?? null, 'note' => $data['note'] ?? null]);
                    if ($cost !== null && $request->boolean('update_cost')) {
                        ShopProductPrice::storeCost((int) $item['product_id'], $variantId, (float) $cost);
                    }
                }

                return $created;
            });
        } catch (InsufficientStockException $e) {
            return $e->toResponse();
        }

        $pieces = array_sum(array_map(fn (ShopStockMovement $movement) => $movement->pieces, $movements));
        $this->logAction($request, ShopLog::class, 'create', 'ShopStock', "Stock movement ({$data['reason']}): " . count($movements) . " items, {$pieces} pcs.", $movements[0]->id, 'ShopStockMovement');

        return $this->respond(ShopStockMovementResource::collection($movements), 201);
    }

    /**
     * @description Moves goods from one warehouse to another - all items or none.
     * @param TransferStockRequest $request {from, to, items: [{product_id, variant_id?, pieces}], document?, note?}.
     * @return JsonResponse 201 {pieces} | 422 unknown goods, not enough pieces in the first one.
     */
    public function transfer(TransferStockRequest $request): JsonResponse
    {
        $data = $request->validated();
        [$from, $to] = [ShopWarehouse::findOrFail($data['from']), ShopWarehouse::findOrFail($data['to'])];
        try {
            DB::transaction(function () use ($data, $from, $to): void {
                // Always in the same order - two transfers of the same goods cannot block each other.
                foreach (collect($data['items'])->map(fn (array $item, int $i) => $item + ['index' => $i])->sortBy([['product_id', 'asc'], ['variant_id', 'asc']]) as $item) {
                    $variantId = empty($item['variant_id']) ? null : (int) $item['variant_id'];
                    if (!StockOverview::row((int) $item['product_id'], $variantId)) {
                        throw Refusal::because('SHOP_GOODS_UNKNOWN', "items.{$item['index']}.product_id", 'Unknown goods, or a product sold only by its variants.');
                    }
                    Stock::transfer((int) $item['product_id'], $variantId, (int) $item['pieces'], $from->reference(), $to->reference(), ['document' => $data['document'] ?? null, 'note' => $data['note'] ?? null]);
                }
            });
        } catch (InsufficientStockException $e) {
            return $e->toResponse();
        }
        $pieces = (int) array_sum(array_column($data['items'], 'pieces'));
        $this->logAction($request, ShopLog::class, 'create', 'ShopStock', "Moved {$pieces} pcs. from {$from->name} to {$to->name}.", null, 'ShopStockMovement');

        return $this->respond(['pieces' => $pieces], 201);
    }

    /**
     * @description What lies in the single places the account works with, or moves goods between.
     * @param Request $request The request.
     * @param ShopProduct $row Row of StockOverview.
     * @return array<int, array{id: int, name: string, available: int, reserved: int}> [] = the e-shop has only the main warehouse.
     */
    private function placesOf(Request $request, ShopProduct $row): array
    {
        // Who moves goods between all places has to know where they are.
        $places = WarehouseAccess::movesAnywhere($request) ? ShopWarehouse::places() : WarehouseAccess::places($request);

        return ShopWarehouse::places()->count() < 2 ? [] : $places->map(function (ShopWarehouse $place) use ($row) {
            $there = StockOverview::row((int) $row->product_id, $row->variant_id === null ? null : (int) $row->variant_id, $place->reference());

            return ['id' => $place->id, 'name' => $place->name, 'available' => (int) $there?->available, 'reserved' => (int) $there?->reserved];
        })->values()->all();
    }

    /**
     * @description Movements with the number of their order.
     * @return Builder<ShopStockMovement>
     */
    private function withOrders(): Builder
    {
        return ShopStockMovement::query()->leftJoin('shop_orders as o', 'o.id', '=', 'shop_stock_movements.order_id')
            ->select('shop_stock_movements.*', 'o.order_number');
    }

    /**
     * @description Condition of the filter on a calculated number of pieces.
     * @param Builder $query Query.
     * @param string $sql Expression of the code.
     * @param string $op Operator of the filter.
     * @param array<int, mixed> $values Values.
     * @return void
     */
    private static function compare($query, string $sql, string $op, array $values): void
    {
        $sign = ['eq' => '=', 'ne' => '!=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='][$op];
        $query->where(fn ($q) => collect($values)->each(fn ($value) => $q->orWhereRaw("{$sql} {$sign} ?", [(int) $value])));
    }

    /**
     * @description Row of the overview.
     * @param ShopProduct $row Row of StockOverview.
     * @return array<string, mixed>
     */
    private static function row(ShopProduct $row): array
    {
        $available = (int) $row->available;
        $reserved = (int) $row->reserved;

        return [
            'id'            => $row->variant_id ? "v{$row->variant_id}" : "p{$row->product_id}",
            'product_id'    => (int) $row->product_id,
            'variant_id'    => $row->variant_id === null ? null : (int) $row->variant_id,
            'product_name'  => $row->product_name,
            'variant_name'  => $row->variant_name,
            'sku'           => $row->sku,
            'ean'           => $row->ean,
            'available'     => $available,
            'reserved'      => $reserved,
            'physical'      => $available + $reserved,
            'warning_level' => (int) $row->warning_level,
            'low'           => (bool) $row->low,
            'on_the_way'    => (int) $row->on_the_way,
            'is_active'     => (bool) $row->is_active,
        ];
    }
}
