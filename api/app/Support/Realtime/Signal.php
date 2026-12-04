<?php
/**
 * @file Signal.php
 * @path app/Support/Realtime/Signal.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One signal of the instant updates: WHAT changed (a registered type) and the ids
 *   of the records - never their data (plan 2.4, zadání 6.2). The browser loads the data through
 *   the usual API, which checks the permissions and the session.
 * @note Only integer values are accepted, so no text, name, e-mail or file can ever travel in a
 *   signal - anything else is refused with InvalidArgumentException.
 * @usage new Signal('portal.thread.message', ['project' => 3, 'thread' => 12, 'message' => 345])
 * @dependencies Realtime (known types).
 */

namespace App\Support\Realtime;

use InvalidArgumentException;

final class Signal
{
    /** @description Form of a type: two to five dot-separated lowercase words. */
    public const TYPE_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){1,4}$/';

    /** @description Form of an id key. */
    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

    /** @description Most ids in one signal. */
    public const MAX_IDS = 8;

    /** @description Version of the shape (the browser ignores another one). */
    public const VERSION = 1;

    /**
     * @param string $type Registered type (Realtime::knownTypes()).
     * @param array<string, int> $ids Ids of the records (non-negative integers).
     * @throws InvalidArgumentException When the type is unknown or an id is not an integer.
     */
    public function __construct(
        public readonly string $type,
        public readonly array $ids = [],
    ) {
        if (strlen($type) > 64 || !preg_match(self::TYPE_PATTERN, $type)) {
            throw new InvalidArgumentException("Invalid signal type '{$type}'.");
        }
        if (!in_array($type, Realtime::knownTypes(), true)) {
            throw new InvalidArgumentException("Unknown signal type '{$type}' - register it (Realtime::CORE_TYPES / AppManifest::realtimeSignals()).");
        }
        if (count($ids) > self::MAX_IDS) {
            throw new InvalidArgumentException('Too many ids in a signal.');
        }
        foreach ($ids as $key => $value) {
            if (!is_string($key) || !preg_match(self::KEY_PATTERN, $key) || !is_int($value) || $value < 0) {
                throw new InvalidArgumentException('A signal carries only ids (non-negative integers).');
            }
        }
    }

    /**
     * @description The message sent to the browser.
     * @return array{v: int, type: string, ids: array<string, int>|object}
     */
    public function payload(): array
    {
        // an empty map as {} (not []) - the browser reads an object
        return ['v' => self::VERSION, 'type' => $this->type, 'ids' => $this->ids === [] ? (object) [] : $this->ids];
    }

    /**
     * @description Identity of the signal (the same signal to the same channel is sent once per request).
     * @return string
     */
    public function key(): string
    {
        $ids = $this->ids;
        ksort($ids);

        return $this->type . '|' . http_build_query($ids);
    }
}
