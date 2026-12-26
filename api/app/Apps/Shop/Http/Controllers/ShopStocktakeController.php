<?php

/**
 * @file ShopStocktakeController.php
 * @path app/Apps/Shop/Http/Controllers/ShopStocktakeController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Stock-taking in the administration: list, start, counting item by item, closing (differences to the stock) and
 *   cancellation.
 * @dependencies Stocktaking, ShopStocktake, ListFilter
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Http\Resources\ShopStocktakeResource;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopStocktake;
use App\Apps\Shop\Services\Stocktaking;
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
 * @description /api/shop/stocktakes.
 */
class ShopStocktakeController extends Controller
{
    use LogsActivity, AppliesSafeSorting;

    /** @description Module of the log rows. */
    private const LOG_MODULE = 'ShopStocktake';

    /**
     * @description List of the stock-takings, the newest first.
     * @param Request $request warehouse_id, search, conditions, sorting, paging, no_pagination (export).
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = ShopStocktake::query()->withProgress();
        if ($search = RequestText::of($request, 'search')) {
            $query->whereRaw(Like::sql('name'), [Like::pattern($search)]);
        }
        ListFilter::apply($query, $request, [
            'name'       => ListField::text('name'),
            'status'     => ListField::choice('status', ShopStocktake::STATUSES),
            'created_at' => ListField::date('created_at'),
        ]);
        WarehouseChoice::narrow($query, $request);
        $this->applySorting($query, $request, 'id', 'desc');

        return $request->boolean('no_pagination')
            ? $this->respond(ShopStocktakeResource::collection($query->get()))
            : $this->respondPaginated($query->paginate(PerPage::of($request)), ShopStocktakeResource::class);
    }

    /**
     * @description A stock-taking with its items.
     * @param int|string $id Id.
     * @return JsonResponse 200 | 404.
     */
    public function show($id): JsonResponse
    {
        return $this->respond(new ShopStocktakeResource(ShopStocktake::withProgress()->with(['items' => fn ($query) => $query->orderBy('id')])->findOrFail($id)));
    }

    /**
     * @description Starts a stock-taking (Stocktaking::start()).
     * @param Request $request {name, note?, warehouse_id?, category_id?, supplier_id?, include_inactive?, include_empty?}.
     * @return JsonResponse 201 with the items | 422 another one is open, no goods.
     */
    public function store(Request $request): JsonResponse
    {
        $stocktake = Stocktaking::start($request->validate([
            'name'             => 'required|string|max:100',
            'note'             => 'nullable|string|max:500',
            'warehouse_id'     => WarehouseChoice::rules($request),
            'category_id'      => 'nullable|integer|exists:shop_categories,id',
            'supplier_id'      => 'nullable|integer|exists:shop_suppliers,id',
            'include_inactive' => 'sometimes|boolean',
            'include_empty'    => 'sometimes|boolean',
        ]));
        $this->log($request, 'create', "Started stock-taking {$stocktake->name}.", $stocktake);

        return $this->show($stocktake->id)->setStatusCode(201);
    }

    /**
     * @description Stores the found pieces of one item.
     * @param Request $request {counted: int|null}.
     * @param int|string $id Stock-taking.
     * @param int|string $item Its item.
     * @return JsonResponse 200 the item | 404 | 422.
     */
    public function count(Request $request, $id, $item): JsonResponse
    {
        $data = $request->validate(['counted' => 'present|nullable|integer|between:0,10000000']);
        $counted = Stocktaking::count(ShopStocktake::findOrFail($id), (int) $item, $data['counted'] === null ? null : (int) $data['counted']);

        return $this->respond(ShopStocktakeResource::item($counted));
    }

    /**
     * @description Writes the differences to the stock and closes the stock-taking.
     * @param Request $request Request.
     * @param int|string $id Id.
     * @return JsonResponse 200 | 422 not open, nothing counted, SHOP_STOCKTAKE_RESERVED {items} = missing pieces are promised
     *   to customers, nothing changed.
     */
    public function close(Request $request, $id): JsonResponse
    {
        $stocktake = ShopStocktake::findOrFail($id);
        $refused = Stocktaking::close($stocktake);
        if ($refused) {
            return response()->json(['message' => 'More pieces are missing than are for sale.', 'error_code' => 'SHOP_STOCKTAKE_RESERVED', 'items' => $refused], 422);
        }
        $this->log($request, 'update', "Closed stock-taking {$stocktake->name}, the differences were written to the stock.", $stocktake);

        return $this->show($id);
    }

    /**
     * @description Gives a stock-taking up without a change of the stock.
     * @param Request $request Request.
     * @param int|string $id Id.
     * @return JsonResponse 200 | 422 not open.
     */
    public function cancel(Request $request, $id): JsonResponse
    {
        $stocktake = ShopStocktake::findOrFail($id);
        Stocktaking::cancel($stocktake);
        $this->log($request, 'update', "Canceled stock-taking {$stocktake->name}, the stock did not change.", $stocktake);

        return $this->show($id);
    }

    /**
     * @description Row of the e-shop log.
     * @param Request $request Request.
     * @param string $event Event.
     * @param string $text Text.
     * @param ShopStocktake $stocktake The stock-taking.
     * @return void
     */
    private function log(Request $request, string $event, string $text, ShopStocktake $stocktake): void
    {
        $this->logAction($request, ShopLog::class, $event, self::LOG_MODULE, $text, $stocktake->id, 'ShopStocktake');
    }
}
