<?php
/**
 * @file UpdateSalesOrderRequest.php
 * @path app/Apps/ProjectPortal/Http/Requests/UpdateSalesOrderRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Validation logic for updating existing sales orders: the team corrects the contact
 *   data, sets the salesman, keeps an internal note and adds files. What the client ordered
 *   (description), the consents, the language and the lead are not accepted - the order stays as
 *   the client sent it (PP-11, 2026-11).
 */

namespace App\Apps\ProjectPortal\Http\Requests;

use App\Rules\AttachmentsTotalSize;
use Illuminate\Foundation\Http\FormRequest;
use App\Apps\ProjectPortal\ProjectPortalApp;
use App\Support\Uploads\AttachmentPolicy;

/**
 * @description Handles request validation for updating existing sales order data.
 */
class UpdateSalesOrderRequest extends FormRequest
{
    /** @description Limits and allowed types of the upload profile (AttachmentPolicy - shared with GET upload-rules). */
    private const LIMITS = ProjectPortalApp::UPLOAD_PROFILES[ProjectPortalApp::UPLOAD_SALES_ORDER];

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

        return [
            'salesman_name'     => 'sometimes|nullable|string|max:255',
            'ico'               => 'sometimes|nullable|string|max:20',
            'client_name'       => 'sometimes|required|string|max:255',
            'client_address'    => 'sometimes|nullable|string|max:500',
            'client_phone'      => 'sometimes|nullable|string|max:255',
            'client_email'      => 'sometimes|required|email|max:255',
            'internal_note'     => 'sometimes|nullable|string|max:5000',
            'attachments'       => ['sometimes', 'nullable', 'array', 'max:' . self::LIMITS['max_files'], new AttachmentsTotalSize(self::LIMITS['max_total_bytes'])],
            'attachments.*'     => AttachmentPolicy::fileRules(ProjectPortalApp::UPLOAD_SALES_ORDER),
        ];
    }

    /**
     * Get custom error messages for validation rules.
     *
     * @return array
     */
    public function messages(): array
    {
        return [
            'attachments.max'      => 'You can add a maximum of ' . self::LIMITS['max_files'] . ' files at once.',
            'attachments.*.mimes'  => 'This file type is not allowed. Please upload a standard document, image, video, or archive.',
            'attachments.*.extensions' => 'This file type is not allowed. Please upload a standard document, image, video, or archive.',
            'attachments.*.max'    => 'The attachment file must not exceed 20 MB.',
        ];
    }
}
