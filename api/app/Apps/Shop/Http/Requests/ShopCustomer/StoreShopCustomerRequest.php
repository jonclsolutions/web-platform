<?php
/**
 * @file StoreShopCustomerRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopCustomer/StoreShopCustomerRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation logic for creating new shop customer profiles.
 */

namespace App\Apps\Shop\Http\Requests\ShopCustomer;

use Illuminate\Foundation\Http\FormRequest;
use App\Apps\Shop\Support\CompanyIds;
use App\Apps\Shop\Support\Phone;

/**
 * @description Handles request validation for shop customer registration, enforcing data integrity and contact information formatting.
 */
class StoreShopCustomerRequest extends FormRequest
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
     * @description IČO / DIČ normalised before validation (spaces removed, upper case) - CompanyIds.
     * @return void
     */
    protected function prepareForValidation(): void
    {
        CompanyIds::normalize($this);
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]); // one customer = one e-mail, whatever the letter case
        }
        Phone::normalize($this, is_string($this->input('country')) ? $this->input('country') : null);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'user_id'     => ['nullable', 'integer', 'exists:users,id', 'unique:shop_customers,user_id'],
            'email'       => ['required', 'email', 'max:150', 'unique:shop_customers,email', 'unique:shop_customer_emails,email'],
            'first_name'  => ['required', 'string', 'max:100'],
            'last_name'   => ['required', 'string', 'max:100'],
            'phone'       => ['nullable', ...Phone::rules()],
            'company'     => ['nullable', 'string', 'max:150'],
            'ico'         => CompanyIds::icoRules(is_string($this->input('country')) ? $this->input('country') : null),
            'dic'         => CompanyIds::DIC_RULE,
            'address'     => ['nullable', 'string', 'max:255'],
            'city'        => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'country'     => ['nullable', 'string', 'max:50'],
            'is_active'   => ['required', 'boolean'],
            'notes'       => ['nullable', 'string', 'max:1000'],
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
            'email.required'      => 'E-mail is required.',
            'email.email'         => 'Enter a valid e-mail address.',
            'email.max'           => 'E-mail can be at most 150 characters.',
            'email.unique'        => 'This e-mail is already registered.',
            'first_name.required' => 'First name is required.',
            'first_name.max'      => 'First name can be at most 100 characters.',
            'last_name.required'  => 'Last name is required.',
            'last_name.max'       => 'Last name can be at most 100 characters.',
            'is_active.required'  => 'Activation status is required.',
        ];
    }
}
