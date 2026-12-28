<?php
/**
 * @file SaveProjectRequest.php
 * @path app/Apps/Helpdesk/Http/Requests/SaveProjectRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Saving a project of the Helpdesk (create and edit). The domain is a host name only
 *   and optional (an app has none); the contacts are the whole list, an address once.
 * @dependencies HelpdeskProject.
 */

namespace App\Apps\Helpdesk\Http\Requests;

use App\Apps\Helpdesk\Models\HelpdeskProject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveProjectRequest extends FormRequest
{
    /** @description A host name: labels of 1-63 letters / digits / dashes (not at the ends), at least two. */
    public const DOMAIN_PATTERN = '/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    /** @description One line of text without control characters. */
    public const LINE_PATTERN = '/^[^\p{C}]+$/u';

    /**
     * @description Plain ASCII without spaces: the database treats `jána@` and `jana@` as the same
     *   address, so a look-alike must never pass for a contact.
     */
    public const EMAIL_PATTERN = '/^[\x21-\x7e]+$/';

    /** @description Longest internal note. */
    public const NOTE_MAX = 2000;

    /** @description Access is checked by the permission of the route. */
    public function authorize(): bool
    {
        return true;
    }

    /** @description Lower-cases the domain and the addresses, an empty optional value is null. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('domain'))) {
            $this->merge(['domain' => strtolower(trim($this->input('domain'))) ?: null]);
        }
        // a request without contacts stays without them (they are kept)
        if (is_array($contacts = $this->input('contacts'))) {
            $this->merge(['contacts' => array_map(fn ($contact) => is_array($contact) && is_string($contact['email'] ?? null)
                ? ['email' => mb_strtolower(trim($contact['email']))] + $contact : $contact, $contacts)]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160', 'regex:' . self::LINE_PATTERN],
            'client' => ['required', 'string', 'max:160', 'regex:' . self::LINE_PATTERN],
            'type' => ['required', Rule::in(HelpdeskProject::TYPES)],
            'domain' => ['nullable', 'string', 'max:253', 'regex:' . self::DOMAIN_PATTERN],
            'note' => ['nullable', 'string', 'max:' . self::NOTE_MAX],
            'contacts' => ['nullable', 'array', 'list', 'max:' . (int) config('helpdesk.max_contacts')],
            'contacts.*' => ['array:name,email'],
            'contacts.*.name' => ['required', 'string', 'max:160', 'regex:' . self::LINE_PATTERN],
            'contacts.*.email' => ['required', 'string', 'email', 'regex:' . self::EMAIL_PATTERN, 'max:190', 'distinct'],
        ];
    }
}
