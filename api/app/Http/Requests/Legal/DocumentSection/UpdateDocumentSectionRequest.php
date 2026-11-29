<?php
/**
 * @file UpdateDocumentSectionRequest.php
 * @path app/Http/Requests/Legal/DocumentSection/UpdateDocumentSectionRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation of a change of a section of the draft: only its heading and content
 *   (the document type, language and position stay - the order is changed by "move", so the
 *   sections of all languages keep their pairs). `expected_updated_at` = the version of the
 *   section the admin edited (its updated_at): a section changed meanwhile by somebody else is
 *   refused with 409 unless it is left out (overwrite).
 */

namespace App\Http\Requests\Legal\DocumentSection;

/**
 * @description Handles validation for partial updates to document sections.
 */
class UpdateDocumentSectionRequest extends StoreDocumentSectionRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'heading'             => 'sometimes|required|string|max:255',
            'content'             => 'sometimes|required|string|max:20000',
            'expected_updated_at' => 'nullable|string|max:40',
        ];
    }
}
