<?php
/**
 * @file UpdateShopOrderRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopOrder/UpdateShopOrderRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation logic for updating existing shop orders, including customer contact details, shipping info, and order line items.
 * @note Ids checked by `exists` are `bail` + `integer` first: a list there made the database rule
 *   crash (500) instead of answering 422 (security audit 2026-11-30, R-01).
 */

namespace App\Apps\Shop\Http\Requests\ShopOrder;

use Illuminate\Foundation\Http\FormRequest;
use App\Apps\Shop\Http\Requests\Concerns\ChecksOrderLines;
use App\Apps\Shop\Support\CompanyIds;

/**
 * @description Handles validation for updating shop orders.
 * @note Implements business logic checks for coupon validity during updates and ensures order item integrity.
 */
class UpdateShopOrderRequest extends FormRequest
{
    use ChecksOrderLines;

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @description IČO / DIČ normalised before validation (spaces removed, upper case) - CompanyIds.
     * @return void
     */
    protected function prepareForValidation(): void
    {
        CompanyIds::normalize($this);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        $orderId = $this->route('id') ?? $this->route('order');

        return [
            'email'                => ['sometimes', 'required', 'email', 'max:150'],
            'first_name'           => ['sometimes', 'required', 'string', 'max:100'],
            'last_name'            => ['sometimes', 'required', 'string', 'max:100'],
            'phone'                => ['sometimes', 'required', 'string', 'max:20'],
            'company'              => ['nullable', 'string', 'max:150'],
            'ico'                  => CompanyIds::ICO_RULE,
            'dic'                  => CompanyIds::DIC_RULE,

            'payment_method_id'    => ['bail', 'sometimes', 'required', 'integer', 'exists:shop_payment_methods,id'],
            'shipping_method_id'   => ['bail', 'sometimes', 'required', 'integer', 'exists:shop_shipping_methods,id'],

            'coupon_id' => [
                'bail',
                'nullable',
                'integer',
                'exists:shop_coupons,id',
                function ($attribute, $value, $fail) use ($orderId) {
    if (!$value) return;

    $order = \App\Apps\Shop\Models\ShopOrder::find($orderId);
    if ($order && $order->coupon_id == $value) {
        return;
    }

    $coupon = \App\Apps\Shop\Models\ShopCoupon::find($value);
    if ($coupon && $coupon->refusal() !== null) {
        $fail('This coupon is no longer valid and cannot be newly assigned to the order.');
    }
}
            ],

            'status'               => ['sometimes', 'required', 'in:pending,confirmed,processing,shipped,delivered,returned,canceled'],
            'payment_status'       => ['sometimes', 'required', 'in:pending,paid,failed,refunded,cod,unpaid'],
            'shipping_address'     => ['sometimes', 'required', 'string', 'max:255'],
            'shipping_city'        => ['sometimes', 'required', 'string', 'max:100'],
            'shipping_postal_code' => ['sometimes', 'required', 'string', 'max:10'],
            'shipping_country'     => ['sometimes', 'required', 'string', 'max:50'],
            'pickup_point'         => ['nullable', 'string', 'max:255'],
            'notes'                => ['nullable', 'string', 'max:1000'],

            'items'                      => ['sometimes', 'required', 'array', 'min:1'],
            'items.*.id'                 => ['nullable', 'integer', 'exists:shop_order_items,id'],
            'items.*.product_id'         => ['bail', 'required_with:items', 'integer', 'exists:shop_products,id'],
            'items.*.product_variant_id' => ['bail', 'nullable', 'integer', 'exists:shop_product_variants,id'],
            'items.*.quantity'           => ['required_with:items', 'integer', 'min:1'],
            'items.*.unit_price'         => ['required_with:items', 'numeric', 'min:0'],
            'items.*.vat_rate'           => ['nullable', 'numeric', 'between:0,100'],

            'delete_items'               => ['nullable', 'array'],
            'delete_items.*'             => ['integer', 'exists:shop_order_items,id'],
            'paid_at'                    => ['nullable', 'date'],
            'shipped_at'                 => ['nullable', 'date'],
            'delivered_at'               => ['nullable', 'date'],
        ];
    }

    /**
     * Get custom error messages for validator errors.
     *
     * @return array
     */
    public function messages(): array
{
    return CompanyIds::MESSAGES + [
        'items.min'            => 'The order must contain at least one item.',
        'items.*.quantity.min' => 'Quantity must be at least 1.',
    ];
}
}
