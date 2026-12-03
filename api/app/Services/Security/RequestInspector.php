<?php
/**
 * @file RequestInspector.php
 * @path app/Services/Security/RequestInspector.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Recognises somebody exploring the server - a bot or a person by hand (issue #84,
 *   patch 1) - and records it as security events (CoreSecurityEvent::record(), aggregated per IP
 *   and 5 minutes, every request a row of its hits):
 *   - `tool_signature`     the User-Agent of a known scanning tool (sqlmap, nikto, nuclei …);
 *   - `malformed_request`  unreadable JSON, a body type the API never takes (XML, serialized
 *                          objects …), invalid UTF-8 in the address, a body over the limit;
 *   - `injection_attempt`  a value of the address, query, chosen headers or body matches a pattern
 *                          of an attack (SQL / NoSQL injection, XSS, template or command injection,
 *                          path traversal, JNDI, XXE, stream wrappers, prototype pollution,
 *                          out-of-band callback domains) - only the NAME of the pattern and of the
 *                          field are stored, never the value;
 *   - `resource_enumeration` one IP (and account) gets 10 or more "record not found / not yours"
 *                          answers in 5 minutes - trying other people's IDs (IDOR).
 * @note Never stores a value of the request (GDPR data minimization) and never breaks it: every
 *   failure is only reported. Runs before the route (middleware DetectProbing in the `api` group,
 *   the probe fallback of routes/seo.php), so the patterns are kept simple and the work is capped
 *   (MAX_VALUES strings of at most MAX_VALUE_LENGTH characters).
 * @note The body of a signed-in admin (a Sanctum token) is not scanned: the admin edits pages, texts
 *   and templates where code and markup are normal content. The address, query and headers are.
 *   Keys that may hold a password or a token are skipped (their value is never looked at).
 * @dependencies CoreSecurityEvent (record, contextFromRequest), Cache (the enumeration counter),
 *   Auth guard `sanctum` (whether the request is of a signed-in admin).
 */

namespace App\Services\Security;

use App\Models\Core\CoreSecurityEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

final class RequestInspector
{
    /** @description Not found / forbidden answers of one actor within the window that make an enumeration. */
    public const ENUMERATION_THRESHOLD = 10;

    /** @description Window of the enumeration counter (seconds) - the same as the event aggregation. */
    private const ENUMERATION_WINDOW = 300;

    /** @description Most strings looked at in one request. */
    private const MAX_VALUES = 200;

    /** @description Longest part of one string looked at. */
    private const MAX_VALUE_LENGTH = 2000;

    /** @description Deepest nesting of the body that is looked at. */
    private const MAX_DEPTH = 4;

    /** @description Headers an attacker typically puts a payload in. */
    private const HEADERS = ['user-agent', 'referer', 'x-forwarded-for', 'x-forwarded-host', 'x-real-ip', 'origin'];

    /** @description Keys whose value is never looked at (passwords, tokens, captcha answers). */
    private const SKIPPED_KEY = '/pass|pwd|secret|token|captcha|signature|otp|^code$/i';

    /** @description Body types the API takes; any other one is `malformed_request`. */
    private const ACCEPTED_TYPES = '#^(application/(json|[\w.+-]+\+json|x-www-form-urlencoded|csp-report)|multipart/form-data|text/plain)\b#i';

    /** @description Known scanning tools in the User-Agent (the name is stored, lower case). */
    private const TOOLS = '/\b(sqlmap|nikto|nuclei|ffuf|gobuster|dirbuster|feroxbuster|wfuzz|wpscan|masscan|zgrab|nmap|'
        . 'acunetix|netsparker|invicti|openvas|nessus|qualys|whatweb|arachni|skipfish|w3af|zaproxy|burp|commix|xsstrike|'
        . 'dalfox|jaeles|joomscan|droopescan|hydra|censysinspect|l9explore|l9tcpid|expanse|fuzz faster u fool)\b/i';

    /**
     * @description Patterns of attacks in a value (name => regex). Kept specific - an ordinary text
     *   (a message of a contact form, a search) must not match.
     * @var array<string, string>
     */
    private const VALUE_PATTERNS = [
        'sqli'      => '/\bunion\b[\s\/*()]+(?:all[\s\/*]+)?select\b|\b(?:sleep|benchmark|pg_sleep)\s*\(\s*\d|\bwaitfor\s+delay\b'
            . '|\binformation_schema\b|[\'")]\s*(?:or|and)\s+[\'"]?\d+[\'"]?\s*=\s*[\'"]?\d+|[\'"]\s*;\s*(?:drop|delete|insert|update|select)\b'
            . '|\b(?:extractvalue|updatexml|load_file)\s*\(/i',
        'xss'       => '/<\s*script\b|javascript\s*:|\bon(?:error|load|mouseover|focus|toggle|begin|animationstart)\s*=|<\s*iframe\b|document\.(?:cookie|domain)\b/i',
        'template'  => '/\{\{\s*\d+\s*[*+]\s*\d+\s*\}\}|\$\{\s*\d+\s*[*+]\s*\d+\s*\}|<%=?\s*\d+\s*[*+]\s*\d+\s*%>|#\{\s*\d+\s*[*+]\s*\d+\s*\}'
            . '|\{\{[^}]{0,80}(?:__class__|__globals__|constructor\.constructor|config\.items)/i',
        'command'   => '/(?:;|\|\|?|&&|\$\(|`)\s*(?:cat|id|whoami|uname|curl|wget|nc|ncat|bash|sh|ping|nslookup|powershell)\b|\/etc\/(?:passwd|shadow)\b|\bcmd(?:\.exe)?\s+\/c\b/i',
        'traversal' => '/(?:\.\.[\/\\\\]){2,}|\.\.[\/\\\\](?:etc|proc|windows|boot)\b/i',
        'jndi'      => '/\$\{\s*(?:jndi|\$\{[^}]{0,20}\}ndi)\s*:/i',
        'xxe'       => '/<!(?:ENTITY|DOCTYPE)\b[^>]{0,200}\b(?:SYSTEM|PUBLIC)\b/i',
        'wrapper'   => '/\b(?:php|expect|phar|gopher|dict|zip):\/\/|\bfile:\/\/\/|\bdata:\/\/text/i',
        'proto'     => '/__proto__|constructor\s*\[\s*[\'"]prototype|constructor\.prototype/i',
        'oast'      => '/\b(?:burpcollaborator\.net|oastify\.com|interact\.sh|oast\.(?:pro|live|site|online|fun|me)|dnslog\.cn|canarytokens\.com)\b/i',
    ];

    /** @description Patterns of a KEY of the query / body (prototype pollution, NoSQL operators). */
    private const KEY_PATTERNS = [
        'proto' => '/^(?:__proto__|constructor|prototype)$/i',
        'nosql' => '/^\$(?:ne|eq|gt|gte|lt|lte|in|nin|where|regex|exists|expr)$/i',
    ];

    /**
     * @description Looks at the request and records what it finds (see the class description).
     * @param Request $request Incoming request.
     * @return void
     */
    public static function inspect(Request $request): void
    {
        try {
            if ($tool = self::tool($request)) {
                self::record('tool_signature', $request, "tool: {$tool}");
            }
            if ($reason = self::malformed($request)) {
                self::record('malformed_request', $request, $reason);
            }
            if ($found = self::injections($request)) {
                self::record('injection_attempt', $request, $found);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @description Counts a "not found / not yours" answer of an API route for the actor (IP and
     *   account); from the ENUMERATION_THRESHOLD-th answer within the window it is recorded as
     *   `resource_enumeration`.
     * @param Request $request The request answered 404 (missing record) or 403 (refused).
     * @param string $reason 'not_found' or 'forbidden' - the note of the hit.
     * @return void
     */
    public static function countMiss(Request $request, string $reason): void
    {
        try {
            if (!$request->is('api/*')) {
                return;
            }
            $bucket = intdiv(now()->timestamp, self::ENUMERATION_WINDOW);
            $key = 'security:enumeration:' . sha1($request->ip() . '|' . ($request->user()?->id ?? '-') . '|' . $bucket);
            Cache::add($key, 0, self::ENUMERATION_WINDOW);
            $count = (int) Cache::increment($key);
            if ($count >= self::ENUMERATION_THRESHOLD) {
                self::record('resource_enumeration', $request, $reason);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @description Records a body over the size limit (PostTooLargeException) - the body itself is
     *   never read.
     * @param Request $request Incoming request.
     * @return void
     */
    public static function tooLarge(Request $request): void
    {
        try {
            self::record('malformed_request', $request, 'too_large');
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @description Name of a known scanning tool in the User-Agent.
     * @param Request $request
     * @return string|null Lower-case name, null = none.
     */
    private static function tool(Request $request): ?string
    {
        $agent = (string) $request->userAgent();

        return $agent !== '' && preg_match(self::TOOLS, $agent, $match) ? strtolower($match[1]) : null;
    }

    /**
     * @description Why the request cannot be an ordinary one of the application (null = it can).
     * @param Request $request
     * @return string|null Short reason: invalid_utf8, invalid_json or the type of the body.
     */
    private static function malformed(Request $request): ?string
    {
        if (!mb_check_encoding(rawurldecode((string) $request->getRequestUri()), 'UTF-8')) {
            return 'invalid_utf8';
        }
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }
        $type = (string) $request->headers->get('content-type', '');
        // A body: a length, a chunked transfer (no length) or content read by PHP (not multipart).
        $hasBody = (int) $request->headers->get('content-length', 0) > 0
            || $request->headers->has('transfer-encoding')
            || (string) $request->getContent() !== '';
        if ($type === '' || !$hasBody) {
            return null;
        }
        if (!preg_match(self::ACCEPTED_TYPES, $type)) {
            return 'content_type: ' . mb_substr((string) preg_replace('/[^\w\/.+-]/', '', strtok($type, ';')), 0, 40);
        }
        if ($request->isJson() && trim((string) $request->getContent()) !== '') {
            json_decode((string) $request->getContent());
            if (json_last_error() !== JSON_ERROR_NONE) {
                return 'invalid_json';
            }
        }

        return null;
    }

    /**
     * @description Patterns of attacks found in the request, as "pattern: field, field; …" (only
     *   names - never the values).
     * @param Request $request
     * @return string|null Null = nothing found.
     */
    private static function injections(Request $request): ?string
    {
        $values = [];
        $keys = [];
        $values['path'] = rawurldecode('/' . ltrim($request->path(), '/'));
        self::collect($request->query->all(), 'query', $values, $keys, 0);
        foreach (self::HEADERS as $header) {
            if ($request->headers->has($header)) {
                $values["header.{$header}"] = (string) $request->headers->get($header);
            }
        }
        if (!self::isSignedInAdmin($request) && !in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $body = $request->isJson() ? $request->json()->all() : $request->request->all();
            self::collect($body, 'body', $values, $keys, 0);
        }

        $found = [];
        foreach ($values as $field => $value) {
            $value = mb_substr($value, 0, self::MAX_VALUE_LENGTH);
            foreach (self::VALUE_PATTERNS as $name => $pattern) {
                if (preg_match($pattern, $value)) {
                    $found[$name][] = $field;
                }
            }
        }
        foreach ($keys as $field => $key) {
            foreach (self::KEY_PATTERNS as $name => $pattern) {
                if (preg_match($pattern, $key)) {
                    $found[$name][] = $field;
                }
            }
        }
        if ($found === []) {
            return null;
        }
        $parts = [];
        foreach ($found as $name => $fields) {
            $parts[] = $name . ': ' . implode(', ', array_slice(array_unique($fields), 0, 3));
        }

        return mb_substr(implode('; ', $parts), 0, 120);
    }

    /**
     * @description Collects the string values (and keys) of a query / body into "field => value",
     *   skipping the keys of passwords and tokens; capped by MAX_VALUES and MAX_DEPTH.
     * @param array $data Query or body.
     * @param string $prefix Field name so far (query, body.items …).
     * @param array<string, string> $values Collected values (by reference).
     * @param array<string, string> $keys Collected keys (by reference).
     * @param int $depth Current nesting.
     * @return void
     */
    private static function collect(array $data, string $prefix, array &$values, array &$keys, int $depth): void
    {
        foreach ($data as $key => $value) {
            if (count($values) + count($keys) >= self::MAX_VALUES) {
                return;
            }
            $name = mb_substr((string) preg_replace('/[^\w$.-]/u', '', (string) $key), 0, 30);
            $field = $prefix . '.' . ($name === '' ? '?' : $name);
            $keys[$field] = (string) $key;
            if (preg_match(self::SKIPPED_KEY, (string) $key)) {
                continue;
            }
            if (is_array($value)) {
                if ($depth < self::MAX_DEPTH) {
                    self::collect($value, $field, $values, $keys, $depth + 1);
                }
            } elseif (is_string($value)) {
                $values[$field] = $value;
            }
        }
    }

    /**
     * @description Whether the request carries a valid token of a signed-in admin account.
     * @param Request $request
     * @return bool
     */
    private static function isSignedInAdmin(Request $request): bool
    {
        return $request->bearerToken() !== null && Auth::guard('sanctum')->user() !== null;
    }

    /**
     * @description Records the event of the request with its note (the row of its hits).
     * @param string $type Event type.
     * @param Request $request
     * @param string $note What was found (no value of the request).
     * @return void
     */
    private static function record(string $type, Request $request, string $note): void
    {
        CoreSecurityEvent::record($type, 'warning', $request->ip(), CoreSecurityEvent::contextFromRequest($request, ['note' => $note]));
    }
}
