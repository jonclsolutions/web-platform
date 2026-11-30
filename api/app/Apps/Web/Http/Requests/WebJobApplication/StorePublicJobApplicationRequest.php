<?php
/**
 * @file StorePublicJobApplicationRequest.php
 * @path app/Apps/Web/Http/Requests/WebJobApplication/StorePublicJobApplicationRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation of the PUBLIC job application of the website (POST job_applications,
 *   audit of the public part 2026-11):
 *   - the position is the slug of an open position (`job`) - never a text from the browser; the
 *     controller writes its title in the primary language (VP-24);
 *   - the phone number follows the one rule of the forms (PhoneNumber, VP-07);
 *   - `lang` (language of the page) picks the privacy policy version kept with the consent (VP-13).
 *   The CV rules, the consent and the limits are those of the administration request.
 * @dependencies StoreWebJobApplicationRequest, PhoneNumber, web_jobs
 */

namespace App\Apps\Web\Http\Requests\WebJobApplication;

use App\Rules\PhoneNumber;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class StorePublicJobApplicationRequest extends StoreWebJobApplicationRequest
{
    /**
     * @description Rules of the administration request with the position given by its slug.
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = Arr::except(parent::rules(), ['position_name']);
        $rules['job'] = ['required', 'string', 'max:80', Rule::exists('web_jobs', 'slug')->where('is_active', true)];
        $rules['phone'] = ['nullable', 'string', new PhoneNumber()];
        $rules['lang'] = ['sometimes', 'nullable', 'string', 'regex:/^[a-z]{2}$/'];

        return $rules;
    }

    /**
     * @description Messages of the administration request and of the position.
     * @return array<string, string>
     */
    public function messages(): array
    {
        return parent::messages() + [
            'job.required' => 'The position is not open any more.',
            'job.exists'   => 'The position is not open any more.',
        ];
    }
}
