<?php
/**
 * @file StoreWebJobApplicationRequest.php
 * @path app/Apps/Web/Http/Requests/WebJobApplication/StoreWebJobApplicationRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Validation of a job application created in the administration, including file type
 *   constraints for CVs - the public form of the website validates with
 *   StorePublicJobApplicationRequest (the position by its slug, the consent recorded, VP-13 / VP-24).
 */

namespace App\Apps\Web\Http\Requests\WebJobApplication;

use Illuminate\Foundation\Http\FormRequest;
use App\Apps\Web\WebApp;
use App\Support\Uploads\AttachmentPolicy;

/**
 * @description Handles request validation for new job applications from the web frontend.
 * @note Enforces security by restricting file types and setting a maximum file size for attachments.
 */
class StoreWebJobApplicationRequest extends FormRequest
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

        return [
            'first_name'    => 'required|string|max:100',
            'last_name'     => 'required|string|max:100',
            'email'         => 'required|email|max:150',
            'phone'         => 'nullable|string|max:30',
            'position_name' => 'required|string|max:150',
            // Within a TEXT column of MariaDB (64 KB) - VP-06.
            'message'       => 'nullable|string|max:5000',
            
            'cv_file'       => ['required', ...AttachmentPolicy::fileRules(WebApp::UPLOAD_JOB_APPLICATION)],
            'dataProcessingAgreement' => 'required|accepted',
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
            'cv_file.required' => 'Please upload your CV.',
            'cv_file.mimes'    => 'Allowed formats for the CV are PDF, Word, images, or archives.',
            'cv_file.extensions' => 'Allowed formats for the CV are PDF, Word, images, or archives.',
            'cv_file.max'      => 'The file must not be larger than 20 MB.',
        ];
    }
}