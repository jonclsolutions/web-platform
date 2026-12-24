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
