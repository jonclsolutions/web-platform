<?php

/**
 * @file AuditLogEventTypesTest.php
 * @path api/tests/Feature/Core/AuditLogEventTypesTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Every event type and module the API writes into the core log is known to the admin
 *   page Logy systému (logs audit LG-08: 49 of ~75 types showed their technical key and could not
 *   be filtered). Reads the code of the API (the literal types of the log calls) and the
 *   configuration of the admin (`erp/…/core-pages/logs/logs.config.ts` + the common types of
 *   `audit-log-page.config.ts`) - a new type without a label fails here.
 * @dependencies
 * - Tests\TestCase.
 * - erp sources (read as text, like KnowledgeBaseTest).
 */

namespace Tests\Feature\Core;

use Tests\TestCase;

/**
 * @description Event types / modules of core_logs vs the admin configuration.
 */
class AuditLogEventTypesTest extends TestCase
{
    /**
     * @description Strings of a TypeScript array literal `<name>: [ … ]` (or `<name> … = [ … ]`).
     * @param string $source TypeScript source.
     * @param string $name Name of the property / constant.
     * @return array<int, string>
     */
    private function tsArray(string $source, string $name): array
    {
        $this->assertSame(1, preg_match('/' . preg_quote($name, '/') . '(?:\s*:\s*readonly\s+string\[\])?\s*[:=]\s*\[(.*?)\]/s', $source, $match), "{$name} not found");
        preg_match_all("/'([^']+)'/", $match[1], $values);

        return $values[1];
    }

    /**
     * @description The types and modules the API writes into core_logs: literal arguments of the
     *   log calls with CoreLog::class (also both sides of a `? :`), `"{$action}_denied"` of the
     *   account actions, the password reset attempts and the rows written directly by commands.
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private function writtenToCoreLog(): array
    {
        $types = [];
        $modules = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app')));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            if (!str_contains($code, 'CoreLog')) {
                continue;
            }
            preg_match_all("/CoreLog::class,\\s*(\\\$\\w+\\s*\\?\\s*'(\\w+)'\\s*:\\s*'(\\w+)'|'(\\w+)')\\s*,\\s*'(\\w+)'/", $code, $calls, PREG_SET_ORDER);
            foreach ($calls as $call) {
                array_push($types, ...array_filter([$call[2] ?? '', $call[3] ?? '', $call[4] ?? '']));
                $modules[] = $call[5];
            }
            if (str_contains($code, '"{$action}_denied"')) {
                array_push($types, 'create_denied', 'update_denied', 'delete_denied', 'restore_denied');
            }
            preg_match_all("/logAttempt\\(\\s*'(\\w+)'/", $code, $attempts);
            array_push($types, ...$attempts[1]);
            preg_match_all("/'event_type'\\s*=>\\s*'(\\w+)'/", $code, $direct);
            array_push($types, ...$direct[1]);
        }

        return [array_values(array_unique($types)), array_values(array_unique($modules))];
    }

    /**
     * @description Every type / module written into core_logs is listed for the admin (its own list
     *   or the common one of every log), so it has a label and a filter option.
     * @input The code of app/; logs.config.ts; audit-log-page.config.ts.
     * @output No written type and no written module missing; at least 50 types found (the scan works).
     */
    public function test_the_admin_knows_every_type_of_the_core_log(): void
    {
        $erp = dirname(base_path()) . '/erp/src/app/admin';
        $page = file_get_contents("{$erp}/core-pages/logs/logs.config.ts");
        $common = file_get_contents("{$erp}/components/audit-log-page/audit-log-page.config.ts");
        $knownTypes = [...$this->tsArray($page, 'eventTypes'), ...$this->tsArray($common, 'AUDIT_LOG_COMMON_EVENT_TYPES')];
        $knownModules = [...$this->tsArray($page, 'modules'), ...$this->tsArray($common, 'AUDIT_LOG_COMMON_MODULES')];

        [$types, $modules] = $this->writtenToCoreLog();

        $this->assertGreaterThanOrEqual(50, count($types));
        $this->assertSame([], array_values(array_diff($types, $knownTypes)), 'Event types written to core_logs without a label in the admin.');
        $this->assertSame([], array_values(array_diff($modules, $knownModules)), 'Modules written to core_logs without a label in the admin.');
    }
}
