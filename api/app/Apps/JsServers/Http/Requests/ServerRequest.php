<?php
/**
 * @file ServerRequest.php
 * @path app/Apps/JsServers/Http/Requests/ServerRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Name and domain of a server of JS Servery (adding and editing): the name of the
 *   client / installation (1-120 characters, no control characters), the domain of the
 *   installation - a host name only (lower case, at least one dot, labels of letters, digits and
 *   dashes, punycode for an international domain; no scheme, port, path or IP address), unique.
 * @note The domain is trimmed and lower-cased before the validation, so `Example.CZ ` and
 *   `example.cz` are the same server.
 * @dependencies JsServersServer (uniqueness)
 */

namespace App\Apps\JsServers\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ServerRequest extends FormRequest
{
    /** @description A host name: labels of 1-63 letters / digits / dashes (not at the ends), at least two, 253 at most. */
    public const DOMAIN_PATTERN = '/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    /** @description Text without control characters (also no line break). */
    public const NAME_PATTERN = '/^[^\p{C}]+$/u';

    /**
     * @description Access is checked by the middleware `sysadmin` of the routes.
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @description Trims the name and normalises the domain.
     * @return void
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'name'   => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'domain' => is_string($this->input('domain')) ? strtolower(trim($this->input('domain'))) : $this->input('domain'),
        ]);
    }

    /**
     * @description See the class description.
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = $this->route('id');

        return [
            'name'   => ['required', 'string', 'max:120', 'regex:' . self::NAME_PATTERN],
            'domain' => ['required', 'string', 'max:253', 'regex:' . self::DOMAIN_PATTERN,
                Rule::unique('js_servers_servers', 'domain')->ignore(is_string($id) && ctype_digit($id) ? (int) $id : null)],
        ];
    }
}
