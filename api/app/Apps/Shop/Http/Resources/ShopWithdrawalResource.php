<?php

/**
 * @file ShopWithdrawalResource.php
 * @path app/Apps/Shop/Http/Resources/ShopWithdrawalResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A withdrawal from the contract for the administration (list and detail).
 * @dependencies ShopWithdrawal, AppTime.
 */

namespace App\Apps\Shop\Http\Resources;

use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Apps\Shop\Models\ShopWithdrawal
 */
class ShopWithdrawalResource extends JsonResource
{
    /** @var bool Whether the answer offers orders the withdrawal may be about. */
    private bool $suggests = false;

    /** @description Adds the possible orders of a withdrawal without one (the detail, not the list). */
    public function withSuggestions(): self
    {
        $this->suggests = true;

        return $this;
    }

    /**
     * @param Request $request Request.
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'order_id'     => $this->order_id,
            'order_number' => $this->order_number,
            // The number and the e-mail belong to one order; false = check the order by hand.
            'matched'      => $this->order_id !== null,
            // The order it belongs to; the number above is what the buyer wrote.
            'linked_order' => $this->whenLoaded('order', fn () => $this->order?->order_number),
            'suggested_orders' => $this->when($this->suggests && $this->order_id === null, fn () => $this->resource->possibleOrders()
                ->map(fn ($order) => ['order_number' => $order->order_number, 'name' => $order->contact()['full_name'], 'created_at' => AppTime::api($order->created_at)])->all()),
            'name'         => $this->name,
            'email'        => $this->email,
            'scope'        => $this->scope,
            'status'       => $this->status,
            'note'         => $this->note,
            'refund_by'    => AppTime::api($this->refundBy()),
            'resolved_at'  => AppTime::api($this->resolved_at),
            'created_at'   => AppTime::api($this->created_at),
            'updated_at'   => AppTime::api($this->updated_at),
        ];
    }
}
