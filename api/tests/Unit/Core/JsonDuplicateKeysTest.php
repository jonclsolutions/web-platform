<?php

/**
 * @file JsonDuplicateKeysTest.php
 * @path api/tests/Unit/Core/JsonDuplicateKeysTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description No JSON file of the repository (texts of the admin and the applications, the
 *   manual, the changelog, the base translations) has the same key twice in one object. A JSON
 *   parser silently keeps the LAST of two equal keys, so the first block is dead text nobody
 *   notices: the admin texts had two "login" sections and edits of the first one never reached
 *   the screen (manual review 2026-12-04). json_decode() cannot report it, so the test scans the
 *   tokens itself.
 * @dependencies
 * - Tests\TestCase.
 * - erp sources next to the API (read as text, like KnowledgeBaseTest); skipped without them.
 */

namespace Tests\Unit\Core;

use Tests\TestCase;

/**
 * @description Duplicate keys in the JSON files of the repository.
 */
class JsonDuplicateKeysTest extends TestCase
{
    /**
     * @description Paths ("a.b.c", array items as "[]") of the keys that repeat within one
     *   object of a valid JSON text.
     * @param string $json JSON text (valid - check it with json_decode() first).
     * @return array<int, string>
     */
    private function duplicateKeys(string $json): array
    {
        // Strings (with escapes) and the brackets / colons are enough: commas, numbers and literals
        // never decide whether a string is a key - a key is the string right before a colon.
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|[{}\[\]:]/', $json, $match);
        $tokens = $match[0];
        $frames = [];
        $pendingKey = null;
        $duplicates = [];

        foreach ($tokens as $index => $token) {
            if ($token === '{' || $token === '[') {
                $parent = $frames === [] ? '' : $frames[array_key_last($frames)]['path'];
                $segment = $pendingKey ?? ($frames !== [] ? '[]' : '');
                $frames[] = ['path' => ltrim($parent . '.' . $segment, '.'), 'keys' => []];
                $pendingKey = null;
                continue;
            }
            if ($token === '}' || $token === ']') {
                array_pop($frames);
                $pendingKey = null;
                continue;
            }
            if ($token === ':') {
                continue;
            }
            if (($tokens[$index + 1] ?? null) === ':' && $frames !== []) {
                $key = (string) json_decode($token);
                $top = array_key_last($frames);
                if (isset($frames[$top]['keys'][$key])) {
                    $duplicates[] = ltrim($frames[$top]['path'] . '.' . $key, '.');
                }
                $frames[$top]['keys'][$key] = true;
                $pendingKey = $key;
                continue;
            }
            $pendingKey = null; // a string value
        }

        return $duplicates;
    }

    /**
     * @description The scanner finds a repeated key at any depth and in an object inside an
     *   array, and does not mistake equal keys of sibling objects, string values that look like
     *   keys or escaped quotes for a repetition.
     * @input A JSON text with "a.b" twice, "items[].id" twice in one item, the same key "x" in two
     *   sibling objects, the value "k" next to the key "k" and a key with \" in it.
     * @output ["a.b", "items.[].id"] - and nothing for a text without repetitions.
     */
    public function test_scanner_finds_only_real_repetitions(): void
    {
        $json = '{"a": {"b": 1, "c": {"x": "b"}, "b": 2}, "d": {"x": 1}, "e": {"x": 2},'
            . ' "items": [{"id": 1, "id": 2}, {"id": 3}], "k": "k", "q\\"k": ":", "z": [1, "z", {}]}';
        $this->assertNotNull(json_decode($json), 'the fixture is valid JSON');

        $this->assertSame(['a.b', 'items.[].id'], $this->duplicateKeys($json));
        $this->assertSame([], $this->duplicateKeys('{"a": {"a": {"a": [{"a": "a"}]}}, "b": "a"}'));
    }

    /**
     * @description Every JSON file of the texts of the admin and the applications, the manual,
     *   the changelog and the base translations is valid and holds no key twice in one object.
     * @input erp/src/**.json and api/resources, api/app (manuals of the applications), api/lang.
     * @output Each file decodes; no duplicate keys (the list names the file and the key path).
     */
    public function test_repository_json_files_have_no_duplicate_keys(): void
    {
        if (!is_dir(base_path('../erp/src'))) {
            $this->markTestSkipped('The admin frontend (erp) is not next to the API.');
        }

        $files = [];
        foreach ([base_path('../erp/src'), base_path('resources'), base_path('app'), base_path('lang')] as $root) {
            if (!is_dir($root)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->getExtension() === 'json') {
                    $files[] = $file->getPathname();
                }
            }
        }
        $this->assertNotEmpty($files);

        $problems = [];
        foreach ($files as $path) {
            $json = (string) file_get_contents($path);
            if (json_decode($json) === null && json_last_error() !== JSON_ERROR_NONE) {
                $problems[] = "{$path}: invalid JSON";
                continue;
            }
            foreach ($this->duplicateKeys($json) as $key) {
                $problems[] = "{$path}: {$key}";
            }
        }

        $this->assertSame([], $problems, 'Keys repeated in one object (only the last one is used)');
    }
}
