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

use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;
use App\Apps\Shop\Http\Requests\Concerns\ChecksOrderLines;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Support\BillingAddress;
use App\Apps\Shop\Support\CompanyIds;
use App\Apps\Shop\Support\Phone;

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
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]); // one customer = one e-mail, whatever the letter case
        }
        $order = $this->order();
        // An older number of another shape stays as it is until somebody changes it.
        if ($this->input('phone') !== $order?->customer_phone) {
            $country = $this->input('shipping_country', $order?->shipping_country);
            Phone::normalize($this, is_string($country) ? $country : null);
        }
    }

    /** @description The edited order. */
    private function order(): ?ShopOrder
    {
        return ShopOrder::withTrashed()->find($this->route('id') ?? $this->route('order'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        $orderId = $this->route('id') ?? $this->route('order');
        $order = $this->order();
        // Goods picked up in the shop need no address, only a company has one for its document.
        $method = $this->input('shipping_method_id', $order?->shipping_method_id);
        $address = ! is_scalar($method) || ShopShippingMethod::needsAddress($method, (bool) $this->input('ico', $order?->customer_ico)) ? 'required' : 'nullable';
        // An order without an address needs one when it is to be delivered - also when the form did not send it.
        $sent = $address === 'required' && $order && ! $order->shipping_address && $this->has('shipping_method_id') ? [] : ['sometimes'];

        return [
            'email'                => ['sometimes', 'required', 'email', 'max:150'],
            'first_name'           => ['sometimes', 'required', 'string', 'max:100'],
            'last_name'            => ['sometimes', 'required', 'string', 'max:100'],
            'phone'                => ['sometimes', 'required', ...Phone::rules($order?->customer_phone, $this)],
            'company'              => ['nullable', 'string', 'max:150'],
            'ico'                  => CompanyIds::icoRules(BillingAddress::companyCountry($this, 'shipping_country'), $order?->customer_ico),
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
            'shipping_address'     => [...$sent, $address, 'string', 'max:255'],
            'shipping_city'        => [...$sent, $address, 'string', 'max:100'],
            'shipping_postal_code' => [...$sent, $address, 'string', 'max:10'],
            'shipping_country'     => [...$sent, $address, 'string', 'max:50'],
            ...BillingAddress::rules(),
            'pickup_point'         => ['nullable', 'string', 'max:255'],
            // Store of the shop (its name and address are written to pickup_point).
            'pickup_warehouse_id'  => ['nullable', 'integer', Rule::exists('shop_warehouses', 'id')->where('type', 'store')],
            'notes'                => ['nullable', 'string', 'max:1000'],
            // Language of the e-mails to the customer.
            'lang'                 => ['sometimes', 'required', Rule::in([...ShopOrder::languages(), $order?->lang])],
            'tracking_number'      => ['nullable', 'string', 'max:100'],
            // Time of the last change the form was opened with (another one = somebody changed the order meanwhile).
            'opened_at'            => ['sometimes', 'nullable', 'string', 'max:40'],

            // An unusual change of the states (OrderProgress::unusual()) is meant.
            'unusual_confirmed'    => ['sometimes', 'boolean'],
            // Whether money returned earlier belongs to a price lowered now (yes when it is not said).
            'count_refund'         => ['sometimes', 'boolean'],
            'send_confirmation'    => ['sometimes', 'boolean'],

            'items'                      => ['sometimes', 'required', 'array', 'min:1'],
            'items.*.id'                 => ['nullable', 'integer', 'exists:shop_order_items,id'],
            'items.*.product_id'         => ['bail', 'required_with:items', 'integer', 'exists:shop_products,id'],
            'items.*.product_variant_id' => ['bail', 'nullable', 'integer', 'exists:shop_product_variants,id'],
            'items.*.quantity'           => ['required_with:items', 'integer', 'min:1', 'max:' . self::MAX_PIECES],
            'items.*.unit_price'         => self::UNIT_PRICE,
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
    return CompanyIds::MESSAGES + Phone::MESSAGES + [
        'items.min'            => 'The order must contain at least one item.',
        'items.*.quantity.min' => 'Quantity must be at least 1.',
    ];
}
}
