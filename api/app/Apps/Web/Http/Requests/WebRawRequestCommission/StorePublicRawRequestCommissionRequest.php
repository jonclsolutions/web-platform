<?php
/**
 * @file StorePublicRawRequestCommissionRequest.php
 * @path app/Apps/Web/Http/Requests/WebRawRequestCommission/StorePublicRawRequestCommissionRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation of the PUBLIC inquiry form of the website (POST raw_request_commissions,
 *   audit of the public part 2026-11):
 *   - only what the visitor fills in - the team's `status`, `priority` and internal `note` are not
 *     accepted at all (VP-01; the controller sets new / neutral / none);
 *   - the consent with the processing of personal data is required (`privacy_consent`, VP-13) -
 *     the controller keeps its time and the privacy policy version;
 *   - `lang` is a two-letter code or nothing (an empty value used to end in a 500, VP-06).
 *   The attachment rules, the phone rule and the limits are those of the administration request.
 * @dependencies StoreWebRawRequestCommissionRequest
 */

namespace App\Apps\Web\Http\Requests\WebRawRequestCommission;

use Illuminate\Support\Arr;

class StorePublicRawRequestCommissionRequest extends StoreWebRawRequestCommissionRequest
{
    /** @description Fields of the team that a visitor never sets. */
    public const TEAM_FIELDS = ['status', 'priority', 'note'];

    /**
     * @description Rules of the administration request without the team's fields, with the
     *   consent and the language of the page.
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = Arr::except(parent::rules(), self::TEAM_FIELDS);
        $rules['lang'] = ['sometimes', 'nullable', 'string', 'regex:/^[a-z]{2}$/'];
        $rules['privacy_consent'] = ['accepted'];

        return $rules;
    }

    /**
     * @description Messages of the administration request and of the consent.
     * @return array<string, string>
     */
    public function messages(): array
    {
        return parent::messages() + [
            'privacy_consent.accepted' => 'The consent with the processing of personal data is required.',
        ];
    }
}
