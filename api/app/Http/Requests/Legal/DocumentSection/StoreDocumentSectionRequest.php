<?php
/**
 * @file StoreDocumentSectionRequest.php
 * @path app/Http/Requests/Legal/DocumentSection/StoreDocumentSectionRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation logic for creating sections within legal documents (of the draft).
 * @note The position is optional - without it the section goes to the end; a taken position is
 *   refused by the controller (unique per document type and language). A heading is required
 *   (the public page numbers and lists the headings).
 * @note Ids checked by `exists` are `bail` + `integer` first: a list there made the database rule
 *   crash (500) instead of answering 422 (security audit 2026-11-30, R-01).
 */

namespace App\Http\Requests\Legal\DocumentSection;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @description Handles validation for document section creation, enforcing structure and language associations.
 */
class StoreDocumentSectionRequest extends FormRequest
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
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'document_type_id' => 'bail|required|integer|exists:document_types,id',
            'position'         => 'nullable|integer|min:1|max:999',
            'heading'          => 'required|string|max:255',
            'content'          => 'required|string|max:20000',
            'lang'             => ['required', 'string', 'regex:/^[a-z]{2}$/'],
        ];
    }
}
