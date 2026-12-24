<?php
/**
 * @file ShopCustomerResource.php
 * @path app/Apps/Shop/Http/Resources/ShopCustomerResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Resource transformation for shop customer profiles.
 * @note The author of the record for the admin (issue #82): WithAuthorship.
 */

namespace App\Apps\Shop\Http\Resources;

use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

/**
 * @description Transforms ShopCustomer model data, formatting personal details and financial aggregates for display.
 */
class ShopCustomerResource extends JsonResource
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
            'user_id' => $this->user_id,
            'email' => $this->email,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'full_name' => $this->getFullName(),
            'phone' => $this->phone,
            'company' => $this->company,
            'ico' => $this->ico,
            'dic' => $this->dic,
            'address' => $this->address,
            'city' => $this->city,
            'postal_code' => $this->postal_code,
            'country' => $this->country,
            'is_active' => (bool) $this->is_active,
            'total_spent' => (float) $this->total_spent,
            // Sums of different currencies side by side - they are never added together.
            'spent_by_currency' => (object) ($this->spent_by_currency ?? []),
            'notes' => $this->notes,
            'created_at' => AppTime::api($this->created_at),
            'updated_at' => AppTime::api($this->updated_at),
            'deleted_at' => AppTime::api($this->deleted_at),
        ] + $this->authorshipFields($request);
    }
}
