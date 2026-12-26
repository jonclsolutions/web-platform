<?php
/**
 * @file UpdateShopPaymentMethodRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopPaymentMethod/UpdateShopPaymentMethodRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation logic for updating existing shop payment methods, including bank details and gateway configurations.
 */

namespace App\Apps\Shop\Http\Requests\ShopPaymentMethod;

use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Support\BankAccount;
use App\Apps\Shop\Support\Currencies;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @description Handles request validation for updating payment method settings.
 * @note Supports both manual bank transfer details and dynamic gateway configurations.
 */
class UpdateShopPaymentMethodRequest extends FormRequest
{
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
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'name'                 => ['required', 'string', 'max:100'],
            'description'          => ['nullable', 'string'],
            // Texts in the other languages of the e-shop.
            ...ShopPaymentMethod::translationRules(),
            // A fee only for the payments in cash - for a card, a wallet or a transfer the law forbids it.
            'price'                => ['required', 'numeric', 'min:0', function (string $attribute, mixed $value, \Closure $fail) {
                if ((float) $value > 0 && !in_array(ShopPaymentMethod::find($this->route('id'))?->code, ShopPaymentMethod::FEE_CODES, true)) {
                    $fail('A fee is allowed only for payments in cash.');
                }
            }],

            ...Currencies::amountRules('currency_prices'),
            // Currencies it can be used for (empty = all).
            'currencies'           => ['nullable', 'array'],
            'currencies.*'         => [Rule::in(Currencies::SUPPORTED)],
            // Banking details for manual transfer methods
            'bank_account_number'  => ['nullable', 'string', 'max:50'],
            'bank_account_code'    => ['nullable', 'string', 'max:10'],
            'bank_iban'            => ['nullable', 'string', 'max:34', function (string $attribute, mixed $value, \Closure $fail) {
                if (!BankAccount::isIban((string) $value)) {
                    $fail('The IBAN is not valid.');
                }
            }],
            'bank_swift_bic'       => ['nullable', 'string', 'regex:/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/'],

            'variable_symbol_type' => ['required', 'in:order_number,phone_number,none'],
            'is_active'            => ['boolean'],
            // Cash in CZK rounded to whole crowns.
            'rounds_cash'          => ['sometimes', 'boolean'],
            'sort_order'           => ['integer'],

            // Keys of the gateway: only written, never read back; an empty field keeps the stored one.
            'stripe_secret_key'    => ['nullable', 'string', 'max:255'],
            'stripe_webhook_secret' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @description Account, IBAN and SWIFT / BIC without spaces, in upper case - as banks print them they come
     *   in groups of four.
     * @return void
     */
    protected function prepareForValidation(): void
    {
        foreach (['bank_account_number', 'bank_account_code', 'bank_iban', 'bank_swift_bic'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => strtoupper((string) preg_replace('/\s+/', '', $this->input($field))) ?: null]);
            }
        }
    }
}
