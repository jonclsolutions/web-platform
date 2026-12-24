<?php

/**
 * @file StoreShopWithdrawalRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopWithdrawal/StoreShopWithdrawalRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation of a withdrawal from the contract sent on the storefront. Only what the
 *   law allows to ask for: the name, the contract and where to send the confirmation - no reason,
 *   no phone, no bank account (they may be asked for later, never as a condition).
 * @dependencies ShopWithdrawalController::store(), PublicFormGuard (captcha, honeypot, quota).
 */

namespace App\Apps\Shop\Http\Requests\ShopWithdrawal;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @description Public form - everybody may send it.
 */
class StoreShopWithdrawalRequest extends FormRequest
{
    /** @return bool */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> Lengths = column sizes of shop_withdrawals. */
    public function rules(): array
    {
        return [
            'name'         => ['required', 'string', 'max:200'],
            'order_number' => ['required', 'string', 'max:50'],
            'email'        => ['required', 'email', 'max:150'],
            'scope'        => ['nullable', 'string', 'max:1000'],
            'lang'         => ['sometimes', 'nullable', 'string', 'max:10'],
        ];
    }
}
