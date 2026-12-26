<?php

/**
 * @file ShopReviewResource.php
 * @path app/Apps/Shop/Http/Resources/ShopReviewResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A review for the administration; the storefront gets only what the buyer wanted to publish.
 * @dependencies DetectsPublicShopRequest
 */

namespace App\Apps\Shop\Http\Resources;

use App\Apps\Shop\Http\Resources\Concerns\DetectsPublicShopRequest;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Apps\Shop\Models\ShopReview
 */
class ShopReviewResource extends JsonResource
{
    use DetectsPublicShopRequest;

    /**
     * @param Request $request Request.
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $shown = ['id' => $this->id, 'rating' => $this->rating, 'author' => $this->author, 'content' => $this->content, 'created_at' => AppTime::api($this->created_at)];

        return $this->isPublicShopRequest($request) ? $shown : $shown + [
            'product_id' => $this->product_id, 'product_name' => $this->product?->name, 'order_id' => $this->order_id, 'order_number' => $this->order?->order_number, 'updated_at' => AppTime::api($this->updated_at),
        ];
    }
}
