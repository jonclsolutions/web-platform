<?php

/**
 * @file ShopPaymentResource.php
 * @path app/Apps/Shop/Http/Resources/ShopPaymentResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description JSON of an online payment for the administration.
 * @dependencies ShopPayment
 */

namespace App\Apps\Shop\Http\Resources;

use App\Apps\Shop\Models\ShopPaymentRefund;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Apps\Shop\Models\ShopPayment
 */
class ShopPaymentResource extends JsonResource
{
    /**
     * @param Request $request Request.
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'status'          => $this->status,
            'amount'          => (float) $this->amount,
            'refunded_amount' => (float) $this->refunded_amount,
            // What can still be returned through the gateway.
            'refundable'      => $this->refundable(),
            'refunds'         => $this->whenLoaded('refunds', fn () => $this->refunds->reverse()->values()->map(fn (ShopPaymentRefund $refund) => [
                'id' => $refund->id, 'amount' => (float) $refund->amount, 'status' => $refund->status, 'note' => $refund->note,
                'created_by' => $refund->created_by_label, 'created_at' => AppTime::api($refund->created_at),
            ])->all()),
            'currency'        => $this->currency,
            'is_test'         => $this->is_test,
            // canceled / duplicate / amount / dispute / lost = the money belongs back to the buyer or the order has to be put right.
            'problem'         => $this->problem,
            'gateway_url'     => $this->gatewayUrl(),
            'created_at'      => AppTime::api($this->created_at),
            'paid_at'         => AppTime::api($this->paid_at),
        ];
    }
}
