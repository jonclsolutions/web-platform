<?php
/**
 * @file SubmitTicketRequest.php
 * @path app/Apps/Helpdesk/Http/Requests/SubmitTicketRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A report of the public page. The impact only for an error / something that does not
 *   match; the project is checked by the controller against the entry.
 * @dependencies HelpdeskTicket, HelpdeskApp (upload profile), AttachmentPolicy.
 */

namespace App\Apps\Helpdesk\Http\Requests;

use App\Apps\Helpdesk\HelpdeskApp;
use App\Apps\Helpdesk\Models\HelpdeskTicket;
use App\Support\Uploads\AttachmentPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SubmitTicketRequest extends FormRequest
{
    /** @description Longest description. */
    public const DESCRIPTION_MAX = 5000;

    /** @description Access is checked by the middleware `helpdesk.session`. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $line = 'regex:' . SaveProjectRequest::LINE_PATTERN;

        return [
            'project' => ['nullable', 'string', 'max:28'],
            'type' => ['required', Rule::in(HelpdeskTicket::TYPES)],
            'impact' => [Rule::requiredIf(fn () => in_array($this->input('type'), HelpdeskTicket::TYPES_WITH_IMPACT, true)), 'nullable', Rule::in(HelpdeskTicket::IMPACTS)],
            'description' => ['required', 'string', 'min:10', 'max:' . self::DESCRIPTION_MAX],
            'name' => ['required', 'string', 'max:160', $line],
            'place' => ['nullable', 'string', 'max:300', $line],
            'happened' => ['nullable', 'string', 'max:160', $line],
            'version' => ['nullable', 'string', 'max:60', $line],
            'lang' => ['nullable', 'string', 'max:8'],
            'attachments' => ['nullable', 'array', 'max:' . HelpdeskApp::UPLOAD_PROFILES[HelpdeskApp::UPLOAD_TICKET]['max_files']],
            'attachments.*' => AttachmentPolicy::fileRules(HelpdeskApp::UPLOAD_TICKET),
        ];
    }
}
