<?php
/**
 * @file UpdateShopCustomerRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopCustomer/UpdateShopCustomerRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation logic for updating existing shop customer profiles.
 */

namespace App\Apps\Shop\Http\Requests\ShopCustomer;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Support\CompanyIds;
use App\Apps\Shop\Support\Phone;

/**
 * @description Handles request validation for updating customer records, ensuring email and user association uniqueness while ignoring the current record ID.
 */
class UpdateShopCustomerRequest extends FormRequest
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
        // An older number of another shape stays as it is until somebody changes it.
        if ($this->input('phone') !== ShopCustomer::withTrashed()->whereKey($this->route('customer') ?? $this->route('id'))->value('phone')) {
            Phone::normalize($this, is_string($this->input('country')) ? $this->input('country') : null);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        // Identify the record being updated from the route (e.g., /api/customers/{customer})
        $customerId = $this->route('customer') ?? $this->route('id');

        return [
            'user_id' => [
                'nullable',
                'integer',
                'exists:users,id',
                Rule::unique('shop_customers', 'user_id')->ignore($customerId)
            ],
            'email' => [
                'required',
                'email',
                'max:150',
                Rule::unique('shop_customers', 'email')->ignore($customerId),
                // An e-mail of a merged record belongs to its customer.
                Rule::unique('shop_customer_emails', 'email')->ignore($customerId, 'customer_id'),
            ],
            'first_name'  => ['required', 'string', 'max:100'],
            'last_name'   => ['required', 'string', 'max:100'],
            'phone'       => ['nullable', ...Phone::rules(ShopCustomer::withTrashed()->whereKey($customerId)->value('phone'), $this)],
            'company'     => ['nullable', 'string', 'max:150'],
            'ico'         => CompanyIds::icoRules(is_string($this->input('country')) ? $this->input('country') : null, ShopCustomer::withTrashed()->whereKey($customerId)->value('ico')),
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
            'email.unique'        => 'This e-mail is already used by another customer.',
            'first_name.required' => 'First name is required.',
            'last_name.required'  => 'Last name is required.',
        ];
    }
}
