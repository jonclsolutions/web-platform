<?php

/**
 * @file ShopReviewController.php
 * @path app/Apps/Shop/Http/Controllers/ShopReviewController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reviews of the goods: the list with deleting for the administration, and the ones of a product for the storefront. They are written on the page of the order.
 * @dependencies ShopReview, ShopFeatures
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Http\Resources\ShopReviewResource;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopReview;
use App\Apps\Shop\Support\ShopFeatures;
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
 * @description /api/shop/reviews and /api/shop/public/products/{id}/reviews.
 */
class ShopReviewController extends Controller
{
    use AppliesSafeSorting;
    use LogsActivity;

    /** @var int Reviews on a page of the storefront. */
    private const PER_PAGE = 10;

    /** @description Fields of the filter builder. @return array<string, ListField> */
    private function filterFields(): array
    {
        return [
            'id'           => ListField::number('id'),
            'rating'       => ListField::choice('rating', ['1', '2', '3', '4', '5']),
            'author'       => ListField::text('author'),
            'content'      => ListField::text('content'),
            'created_at'   => ListField::date('created_at'),
        ];
    }

    /**
     * @description List of the reviews, newest first.
     * @param Request $request search (goods, name, text), filters, sorting, paging, no_pagination (export).
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = ShopReview::ofBuyers()->with(['product', 'order']);
        if ($search = RequestText::of($request, 'search')) {
            $query->where(fn ($q) => $q->whereRaw(Like::sql('author'), [Like::pattern($search)])->orWhereRaw(Like::sql('content'), [Like::pattern($search)])
                ->orWhereHas('product', fn ($product) => $product->whereRaw(Like::sql('name'), [Like::pattern($search)])));
        }
        ListFilter::apply($query, $request, $this->filterFields());
        $this->applySorting($query, $request, 'id', 'desc');

        return $request->boolean('no_pagination')
            ? $this->respond(ShopReviewResource::collection($query->get()))
            : $this->respondPaginated($query->paginate(PerPage::of($request)), ShopReviewResource::class);
    }

    /**
     * @description A review.
     * @param int $id Id.
     * @return JsonResponse 200 | 404.
     */
    public function show(int $id): JsonResponse
    {
        return $this->respond(new ShopReviewResource(ShopReview::ofBuyers()->with(['product', 'order'])->findOrFail($id)));
    }

    /**
     * @description Deletes a review for good. The log keeps the stars and the goods, not the text of the buyer.
     * @param Request $request Request.
     * @param int $id Id.
     * @return JsonResponse 204 | 404.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $review = ShopReview::ofBuyers()->with('product')->findOrFail($id);
        $review->delete();
        $this->logAction($request, ShopLog::class, 'delete', 'ShopReview', "Deleted a review ({$review->rating} of 5) of product: {$review->product?->name}", $id, 'ShopReview');

        return response()->json(null, 204);
    }

    /**
     * @description Reviews of goods for the storefront, newest first.
     * @param Request $request {page?}.
     * @param int|string $id Goods on sale.
     * @return JsonResponse 200 page of {id, rating, author, content, created_at} | 404 also when the part is switched off.
     */
    public function publicIndex(Request $request, $id): JsonResponse
    {
        abort_unless(ShopFeatures::on(ShopFeatures::REVIEWS), 404);
        $product = ShopProduct::onSale()->findOrFail($id);

        return $this->respondPaginated(ShopReview::ofBuyers()->where('product_id', $product->id)->orderByDesc('created_at')->orderByDesc('id')->paginate(self::PER_PAGE), ShopReviewResource::class);
    }
}
