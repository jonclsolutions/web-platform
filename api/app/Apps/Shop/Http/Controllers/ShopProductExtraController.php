<?php

/**
 * @file ShopProductExtraController.php
 * @path app/Apps/Shop/Http/Controllers/ShopProductExtraController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Related goods, parameters and files of a product.
 * @dependencies ProductExtras, ShopFeatures
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductFile;
use App\Apps\Shop\Models\ShopProductParameter;
use App\Apps\Shop\Services\ProductExtras;
use App\Apps\Shop\Support\ShopFeatures;
use App\Apps\Shop\Support\ShopLanguage;
use App\Http\Controllers\Controller;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @description /api/shop/products/{id}/extras and the files for the customers.
 */
class ShopProductExtraController extends Controller
{
    use LogsActivity;

    /**
     * @description What the product has.
     * @param int|string $id Product.
     * @return JsonResponse 200 ProductExtras::of() with edit_version | 404.
     */
    public function show($id): JsonResponse
    {
        $this->needsSome();

        $product = ShopProduct::findOrFail($id);

        return $this->respond(ProductExtras::of($product) + ['edit_version' => ProductExtras::version($product)]);
    }

    /**
     * @description Saves the whole window; a part that is switched off stays as it is.
     * @param Request $request {related?: ids, parameters?: [{id?, name, value, translations?}], downloads?: [{id?, name, translations?, file?}], edit_version?} - a form with files.
     * @param int|string $id Product.
     * @return JsonResponse 200 ProductExtras::of() | 404 | 409 SHOP_PRODUCT_CHANGED | 422.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $this->needsSome();
        $product = ShopProduct::findOrFail($id);
        if ($request->filled('edit_version') && $request->input('edit_version') !== ProductExtras::version($product)) {
            return response()->json(['message' => 'Somebody changed the product meanwhile.', 'error_code' => 'SHOP_PRODUCT_CHANGED'], 409);
        }
        $limit = ProductExtras::LIMITS;
        $types = implode(',', ProductExtras::EXTENSIONS);
        $files = ShopProductFile::where('product_id', $product->id)->pluck('id')->all();
        $data = $request->validate([
            'related'            => "nullable|array|max:{$limit[ShopFeatures::RELATED]}",
            'related.*'          => ['integer', 'distinct', Rule::exists('shop_products', 'id')->withoutTrashed()],
            'parameters'         => "nullable|array|max:{$limit[ShopFeatures::PARAMETERS]}",
            'parameters.*.id'    => 'nullable|integer',
            'parameters.*.name'  => 'required|string|max:100',
            'parameters.*.value' => 'required|string|max:500',
            'downloads'          => "nullable|array|max:{$limit[ShopFeatures::DOWNLOADS]}",
            'downloads.*.id'     => ['nullable', 'integer', Rule::in($files)],
            'downloads.*.name'   => 'required|string|max:150',
            'downloads.*.file'   => ['nullable', 'required_without:downloads.*.id', 'file', 'max:' . ProductExtras::MAX_KB, "mimes:{$types}", "extensions:{$types}"],
        ] + ShopProductParameter::translationRules('parameters.*.translations') + ShopProductFile::translationRules('downloads.*.translations'));

        ProductExtras::save($product, $data);
        $this->logAction($request, ShopLog::class, 'update', 'ShopProduct', "Updated parameters, files and related goods of product: {$product->name}", $product->id, 'ShopProduct');

        return $this->respond(ProductExtras::of($product));
    }

    /**
     * @description A file for the administration, also of goods that are not on sale.
     * @param Request $request {lang?}.
     * @param int|string $id Product.
     * @param int|string $file File.
     * @return StreamedResponse 200 | 404.
     */
    public function file(Request $request, $id, $file): StreamedResponse
    {
        return ProductExtras::download(ShopProduct::findOrFail($id), (int) $file, ShopLanguage::of($request));
    }

    /**
     * @description A file for the customers.
     * @param Request $request {lang?}.
     * @param int|string $id Goods on sale.
     * @param int|string $file File.
     * @return StreamedResponse 200 | 404 also when the part is switched off.
     */
    public function publicFile(Request $request, $id, $file): StreamedResponse
    {
        abort_unless(ShopFeatures::on(ShopFeatures::DOWNLOADS), 404);

        return ProductExtras::download(ShopProduct::onSale()->findOrFail($id), (int) $file, ShopLanguage::of($request));
    }

    /** @description 404 when the e-shop uses none of the three parts. */
    private function needsSome(): void
    {
        abort_unless(array_filter(ProductExtras::PARTS, ShopFeatures::on(...)) !== [], 404);
    }
}
