<?php
/**
 * @file SaveShopManufacturerRequest.php
 * @path app/Apps/Shop/Http/Requests/ShopManufacturer/SaveShopManufacturerRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation of a manufacturer (new and edited): everything the page of a product must show.
 */

namespace App\Apps\Shop\Http\Requests\ShopManufacturer;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * @description The responsible person is required only for a manufacturer outside the EU.
 */
class SaveShopManufacturerRequest extends FormRequest
{
    /** @description The permission is checked by the route. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @description Rules of the fields.
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name'              => 'required|string|min:2|max:200',
            'address'           => 'required|string|min:5|max:255',
            'contact'           => ['required', 'string', 'max:200', $this->electronicAddress()],
            'outside_eu'        => 'required|boolean',
            'eu_person_name'    => 'exclude_unless:outside_eu,true|required|string|min:2|max:200',
            'eu_person_address' => 'exclude_unless:outside_eu,true|required|string|min:5|max:255',
            'eu_person_contact' => ['exclude_unless:outside_eu,true', 'required', 'string', 'max:200', $this->electronicAddress()],
            'notes'             => 'nullable|string|max:1000',
        ];
    }

    /** @description "1" / "true" of the form as a boolean, so that `exclude_unless` compares one value. */
    protected function prepareForValidation(): void
    {
        $outside = filter_var($this->input('outside_eu'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($this->has('outside_eu') && $outside !== null) {
            $this->merge(['outside_eu' => $outside]);
        }
    }

    /** @description An e-mail or a http(s) address of a page (it becomes a link on the web). */
    private function electronicAddress(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $email = filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
            $page = is_string($value) && preg_match('~^https?://~i', $value) && filter_var($value, FILTER_VALIDATE_URL) !== false;
            if (! $email && ! $page) {
                $fail('Enter an e-mail or a web address that starts with https://.');
            }
        };
    }
}
