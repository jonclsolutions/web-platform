<?php
/**
 * @file StoreSalesOrderRequest.php
 * @path app/Apps/ProjectPortal/Http/Requests/StoreSalesOrderRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Validation logic for creating new sales orders, including file attachments and required agreements.
 *
 * @security `lead_id` was validated with `exists` on this PUBLIC request - the
 *   different 422 answers let anyone probe which lead ids exist (open finding #2). The field is
 *   gone: the lead is resolved only from the unguessable `lead_token` in the controller.
 * @security (audit of the public part 2026-11) `lead_token` is required - an order without the
 *   link of a lead is refused (VP-05); the salesman is never taken from the form (the lead's);
 *   the description and the phone have the limits of the form (VP-06 / VP-07).
 */

namespace App\Apps\ProjectPortal\Http\Requests;

use App\Rules\AttachmentsTotalSize;
use App\Rules\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use App\Apps\ProjectPortal\ProjectPortalApp;
use App\Support\Uploads\AttachmentPolicy;

/**
 * @description Handles request validation for new sales order submission.
 * @note Implements strict file extension and size validation to ensure security.
 */
class StoreSalesOrderRequest extends FormRequest
{
    /** @description Limits and allowed types of the upload profile (AttachmentPolicy - shared with GET upload-rules). */
    private const LIMITS = ProjectPortalApp::UPLOAD_PROFILES[ProjectPortalApp::UPLOAD_SALES_ORDER];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Only the form of a lead's link creates an order (VP-05) - the controller resolves the lead.
            'lead_token'        => 'required|string|max:128',
            'client_name'       => 'required|string|max:255',
            'client_email'      => 'required|email|max:255',
            // Within a TEXT column of MariaDB (64 KB) - VP-06.
            'order_description' => 'required|string|max:10000',
            'ico'               => 'nullable|string|max:20',
            'client_address'    => 'nullable|string|max:500',
            // One rule with the form (VP-07).
            'client_phone'      => ['nullable', 'string', new PhoneNumber()],
            'lang'              => ['sometimes', 'nullable', 'string', 'regex:/^[a-z]{2}$/'],
            'attachments'       => ['nullable', 'array', 'max:' . self::LIMITS['max_files'], new AttachmentsTotalSize(self::LIMITS['max_total_bytes'])],
            'attachments.*'     => AttachmentPolicy::fileRules(ProjectPortalApp::UPLOAD_SALES_ORDER),
            'dataProcessingAgreement' => 'required|accepted',
            'tosAgreement'            => 'required|accepted',
        ];
    }

    public function messages(): array
    {
        return [
            'attachments.max'                  => 'You can upload a maximum of ' . self::LIMITS['max_files'] . ' files.',
            'attachments.*.mimes'              => 'This file type is not allowed. Please upload a standard document, image, video, or archive.',
            'attachments.*.extensions'         => 'This file type is not allowed. Please upload a standard document, image, video, or archive.',
            'attachments.*.max'                => 'Each file may not be greater than 20 MB.',
            'dataProcessingAgreement.accepted' => 'You must agree to data processing to submit.',
            'tosAgreement.accepted'            => 'You must agree to the terms of service to submit.',
            'lead_token.required'              => 'The order form opens only from the link sent by the supplier.',
        ];
    }
}
