<?php
/**
 * @file QueryValues.php
 * @path app/Support/Audit/QueryValues.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Cuts the values a database error quotes out of a text written to a log: the SQL
 *   with its bindings that Laravel appends (`(Connection: …, SQL: insert … values (…))`) and the
 *   value of a duplicate entry (MySQL / MariaDB) - they may be personal data. Shared by the audit
 *   rows (LogsActivity) and the application log (DatabaseLogHandler).
 * @dependencies ModelChanges::MASK.
 */

namespace App\Support\Audit;

final class QueryValues
{
    /**
     * @description The text without the SQL and the duplicate value of a database error.
     * @param string $text Log text (often "… failed: " . $exception->getMessage()).
     * @return string
     */
    public static function strip(string $text): string
    {
        $text = (string) preg_replace('/\s*\(Connection: .*SQL: .*\)/s', ' (SQL omitted)', $text);

        return (string) preg_replace("/Duplicate entry '.*?' for key/s", "Duplicate entry '" . ModelChanges::MASK . "' for key", $text);
    }
}
