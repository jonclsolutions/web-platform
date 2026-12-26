<?php
/**
 * @file UpdateShopCouponRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopCoupon/UpdateShopCouponRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation logic for updating existing discount coupons.
 */

namespace App\Apps\Shop\Http\Requests\ShopCoupon;

use App\Apps\Shop\Support\Currencies;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @description Handles validation for coupon updates, excluding current record from uniqueness constraints.
 */
class UpdateShopCouponRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool { return true; }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        $id = $this->route('coupon') ?? $this->route('id');

        return [
            'code' => [
                'required',
                'string',
                'min:3',
                'max:50',
                Rule::unique('shop_coupons', 'code')->ignore($id),
            ],
            'description' => 'nullable|string|max:255',
            'discount_type' => 'required|in:percent,fixed',
            // More than 100 % would pay the buyer.
            'discount_value' => ['required', 'numeric', 'min:0', $this->input('discount_type') === 'percent' ? 'max:100' : 'max:99999999'],
            'max_usage' => 'nullable|integer|min:1',
            'max_usage_per_customer' => 'nullable|integer|min:1|max:1000000',
            'min_order_amount' => 'nullable|numeric|min:0',
            // Amounts in the other currencies (a fixed discount and the minimum).
            'currency_prices' => ['nullable', Currencies::keysRule()],
            'currency_prices.*' => 'array:discount_value,min_order_amount',
            'currency_prices.*.*' => 'nullable|numeric|min:0|max:99999999',
            'applies_to' => 'required|in:all,products,categories',
            // A coupon for chosen goods says for which ones - an empty choice would apply to nothing.
            'target_ids' => [Rule::requiredIf(fn () => in_array($this->input('applies_to'), ['products', 'categories'], true)), 'nullable', 'array', 'max:500'],
            'target_ids.*' => ['integer', Rule::exists($this->input('applies_to') === 'categories' ? 'shop_categories' : 'shop_products', 'id')],
            'valid_from' => 'nullable|date',
            // Compared only with a text (or missing) start - a number there crashed the date parser of the
            // rule (500, audit 2026-11-30 R-01); the start itself then fails its own 'date' rule.
            'valid_until' => ['bail', 'nullable', 'date', ...(
                $this->input('valid_from') === null || is_string($this->input('valid_from')) ? ['after_or_equal:valid_from'] : []
            )],
            'is_active' => 'required|boolean',
        ];
    }

    /**
     * Prepare data for validation.
     *
     * @return void
     */
    protected function prepareForValidation()
    {
        if ($this->input('applies_to') === 'all') {
            $this->merge(['target_ids' => null]);
        }
        if ($this->has('is_active')) {
            $this->merge([
                'is_active' => filter_var($this->is_active, FILTER_VALIDATE_BOOLEAN),
            ]);
        }
    }

    /**
     * Define custom error messages.
     *
     * @return array
     */
    public function messages(): array
    {
        return [
            'code.required' => 'The coupon code is required.',
            'code.unique' => 'This coupon code already exists.',
            'discount_type.required' => 'The discount type is required.',
            'target_ids.required' => 'Choose the products or categories the coupon applies to.',
            'discount_value.required' => 'The discount value is required.',
            'discount_value.max' => 'The discount is too high (a percent discount can be at most 100).',
            'valid_until.after_or_equal' => 'The expiration date must be a date after or equal to the start date.',
        ];
    }
}
