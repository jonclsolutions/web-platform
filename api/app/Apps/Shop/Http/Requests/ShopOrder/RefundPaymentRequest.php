<?php

/**
 * @file RefundPaymentRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopOrder/RefundPaymentRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation of a refund of an online payment. How much is left of the payment is checked by OnlineRefunds.
 * @dependencies none
 */

namespace App\Apps\Shop\Http\Requests\ShopOrder;

use Illuminate\Foundation\Http\FormRequest;

class RefundPaymentRequest extends FormRequest
{
    /** @description The permission is checked by the route. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:99999999'],
            // Internal, the buyer does not see it.
            'note'   => ['nullable', 'string', 'max:500'],
            'notify' => ['sometimes', 'boolean'],
        ];
    }
}
