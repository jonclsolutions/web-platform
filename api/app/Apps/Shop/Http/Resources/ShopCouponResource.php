<?php
/**
 * @file ShopCouponResource.php
 * @path app/Apps/Shop/Http/Resources/ShopCouponResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Resource transformation for shop discount coupons.
 * @note The author of the record for the admin (issue #82): WithAuthorship.
 */

namespace App\Apps\Shop\Http\Resources;

use App\Apps\Shop\Models\ShopCoupon;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

/**
 * @description Transforms ShopCoupon model data into standardized ISO-8601 compliant JSON.
 */
class ShopCouponResource extends JsonResource
{
    use WithAuthorship;

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // The form sends it back, a change made meanwhile is not overwritten (RefusesStaleEdit).
            'edit_version' => $this->resource->editVersion(),
            'code' => $this->code,
            'description' => $this->description,
            'discount_type' => $this->discount_type,
            'discount_value' => $this->discount_value,
            'max_usage' => $this->max_usage,
            'usage_count' => $this->usage_count,
            'max_usage_per_customer' => $this->max_usage_per_customer,
            'min_order_amount' => $this->min_order_amount,
            'currency_prices' => (object) ($this->currency_prices ?? []),
            'applies_to' => $this->applies_to,
            'target_ids' => array_map('intval', $this->target_ids ?? []),
            // days of the installation ("2026-12-31"), the last one valid as a whole (audit U4, U5)
            'valid_from' => ShopCoupon::validityDay($this->valid_from),
            'valid_until' => ShopCoupon::validityDay($this->valid_until),
            // the same bounds as moments (UTC ISO) - a check in the browser compares moments, never a
            // day read as midnight of another zone (audit 2026-12-03, 2nd round R1)
            'valid_from_at' => AppTime::api($this->valid_from),
            'valid_until_at' => AppTime::api($this->valid_until),
            'is_active' => (bool)$this->is_active,
            'created_at' => AppTime::api($this->created_at),
            'updated_at' => AppTime::api($this->updated_at),
            'deleted_at' => AppTime::api($this->deleted_at),
        ] + $this->authorshipFields($request);
    }
}
