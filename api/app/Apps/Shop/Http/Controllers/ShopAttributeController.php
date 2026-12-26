<?php

/**
 * @file ShopAttributeController.php
 * @path app/Apps/Shop/Http/Controllers/ShopAttributeController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Attributes of the variants and their values. A value some variant has cannot be deleted.
 * @dependencies ShopAttribute, ShopAttributeValue, SaveShopAttributeRequest
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Http\Requests\ShopAttribute\SaveShopAttributeRequest;
use App\Apps\Shop\Http\Resources\ShopAttributeResource;
use App\Apps\Shop\Models\ShopAttribute;
use App\Apps\Shop\Models\ShopAttributeValue;
use App\Apps\Shop\Models\ShopLog;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @description Admin API of the attributes.
 */
class ShopAttributeController extends Controller
{
    use LogsActivity, AppliesSafeSorting;

    /** @description Error of deleting a value (or an attribute with it) that some variant has. */
    public const USED = 'SHOP_ATTRIBUTE_USED';

    /**
     * @description List with the values; `no_pagination` for the choice in the form of a product.
     * @param Request $request Filters, search (also in the values), sorting.
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = ShopAttribute::with('values');
        if ($search = RequestText::of($request, 'search')) {
            $like = Like::pattern($search);
            $query->where(fn ($q) => $q->whereRaw(Like::sql('name'), [$like])->orWhereHas('values', fn ($v) => $v->whereRaw(Like::sql('name'), [$like])));
        }
        ListFilter::apply($query, $request, ['id' => ListField::number('id'), 'name' => ListField::text('name'), 'created_at' => ListField::date('created_at')]);
        $this->applySorting($query, $request, 'id', 'asc');

        return $request->boolean('no_pagination')
            ? $this->respond(ShopAttributeResource::collection($query->get()))
            : $this->respondPaginated($query->paginate(PerPage::of($request)), ShopAttributeResource::class);
    }

    /** @description One attribute. */
    public function show(int $id): JsonResponse
    {
        return $this->respond(new ShopAttributeResource(ShopAttribute::with('values')->findOrFail($id)));
    }

    /** @description New attribute with its values. */
    public function store(SaveShopAttributeRequest $request): JsonResponse
    {
        return $this->save($request, new ShopAttribute(), 'create');
    }

    /**
     * @description Edited attribute: the values that are not in the request are deleted.
     * @return JsonResponse 200 | 404 | 422 SHOP_ATTRIBUTE_USED.
     */
    public function update(SaveShopAttributeRequest $request, int $id): JsonResponse
    {
        return $this->save($request, ShopAttribute::findOrFail($id), 'update');
    }

    /**
     * @description Deletes an attribute with its values.
     * @return JsonResponse 204 | 404 | 422 SHOP_ATTRIBUTE_USED.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $attribute = ShopAttribute::with('values')->findOrFail($id);
        if (ShopAttributeValue::usedAmong($attribute->values->modelKeys())) {
            return $this->used();
        }
        DB::transaction(function () use ($attribute): void {
            $attribute->values->each->delete();
            $attribute->delete();
        });
        $this->logAction($request, ShopLog::class, 'delete', 'ShopAttribute', "Deleted attribute: {$attribute->name}", $id, 'ShopAttribute');

        return response()->json(null, 204);
    }

    /**
     * @description Stores the attribute and its values in the order of the request.
     * @param SaveShopAttributeRequest $request {name, translations?, values: [{id?, name, translations?}]}
     * @param ShopAttribute $attribute New or edited one.
     * @param string $action create | update (log).
     * @return JsonResponse
     */
    private function save(SaveShopAttributeRequest $request, ShopAttribute $attribute, string $action): JsonResponse
    {
        $data = $request->validated();
        $kept = array_filter(array_column($data['values'], 'id'));
        $gone = $attribute->exists ? $attribute->values()->whereKeyNot($kept)->get() : collect();
        if ($gone->isNotEmpty() && ShopAttributeValue::usedAmong($gone->modelKeys())) {
            return $this->used();
        }
        DB::transaction(function () use ($attribute, $data, $gone): void {
            $texts = fn (array $row) => ['name' => Str::squish($row['name'])] + (array_key_exists('translations', $row) ? ['translations' => $row['translations']] : []);
            $attribute->fill($texts($data))->save();
            $gone->each->delete();
            $own = $attribute->values()->get()->keyBy('id');
            foreach ($data['values'] as $index => $row) {
                // Only values of this attribute - a foreign id is a new value.
                ($own->get($row['id'] ?? 0) ?? $attribute->values()->make())->fill($texts($row) + ['sort_order' => $index + 1])->save();
            }
        });
        $this->logAction($request, ShopLog::class, $action, 'ShopAttribute', ($action === 'create' ? 'Created' : 'Updated') . " attribute: {$attribute->name}", $attribute->id, 'ShopAttribute');

        return $this->respond(new ShopAttributeResource($attribute->load('values')), $action === 'create' ? 201 : 200);
    }

    /** @description Refusal: some variant has the value. */
    private function used(): JsonResponse
    {
        return response()->json(['message' => 'Some variants have this value.', 'error_code' => self::USED], 422);
    }
}
