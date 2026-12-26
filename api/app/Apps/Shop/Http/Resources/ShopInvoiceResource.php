<?php

/**
 * @file ShopInvoiceResource.php
 * @path app/Apps/Shop/Http/Resources/ShopInvoiceResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description JSON of an issued document for the administration.
 * @dependencies ShopInvoice
 */

namespace App\Apps\Shop\Http\Resources;

use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Apps\Shop\Models\ShopInvoice
 */
class ShopInvoiceResource extends JsonResource
{
    /**
     * @param Request $request Request.
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'kind'         => $this->kind,
            'number'       => $this->number,
            'order_id'     => $this->order_id,
            'order_number' => $this->order_number,
            'customer'     => $this->customer,
            'without_vat'  => $this->data['without_vat'],
            'issued_on'    => $this->issued_on->toDateString(),
            'supplied_on'  => $this->supplied_on->toDateString(),
            'due_on'       => $this->due_on?->toDateString(),
            'currency'     => $this->currency,
            'total'        => (float) $this->total,
            // Whole price of an invoice, also with what the payment documents before it have already covered.
            'price'        => $this->data['price'] ?? null,
            'vat'          => round(array_sum(array_column($this->data['vat'], 'vat')), 2),
            'to_pay'       => $this->data['to_pay'],
            'sent_at'      => AppTime::api($this->sent_at),
            'created_at'   => AppTime::api($this->created_at),
        ];
    }
}
