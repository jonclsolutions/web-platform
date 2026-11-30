<?php
/**
 * @file AuditLogPseudonymizer.php
 * @path app/Support/Audit/AuditLogPseudonymizer.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Removes the e-mail of an account deleted for good from every audit log (the core
 *   log, the log of each application) and from the security events: the author column, the
 *   descriptions and the stored details get "deleted account #<id>" instead (GDPR art. 17 - the
 *   log keeps what happened and the id, by which the account is still traceable in the history,
 *   but no longer the e-mail).
 * @note Runs after the account is deleted and its deletion is logged (that row is cleaned too).
 *   A replaced value may be longer than the e-mail - the description is cut to its column.
 * @dependencies CoreLog, AppRegistry (logs of the applications), core_security_events.
 */

namespace App\Support\Audit;

use App\Models\Core\CoreLog;
use App\Models\Core\CoreSecurityEvent;
use App\Support\Apps\AppRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AuditLogPseudonymizer
{
    /** @description Longest description of an audit log row (AuditLogSchema). */
    private const DESCRIPTION_MAX = 1000;

    /**
     * @description Label of a deleted account in the logs (the admin translates it).
     * @param int $id Id of the account.
     * @return string
     */
    public static function label(int $id): string
    {
        return "deleted account #{$id}";
    }

    /**
     * @description Replaces the e-mail of a deleted account in all logs. A failure is only logged -
     *   the account is already deleted, the answer of the admin must not fail.
     * @param int $id Id of the deleted account.
     * @param string $email Its e-mail.
     * @return int Changed rows (all tables together).
     */
    public static function forgetAccount(int $id, string $email): int
    {
        if (trim($email) === '') {
            return 0;
        }
        $label = self::label($id);
        $changed = 0;

        try {
            foreach (self::logTables() as $table) {
                // Rows of the account as the author.
                $changed += DB::table($table)->where('user_id_plain', (string) $id)
                    ->where('user_plain', '!=', $label)->update(['user_plain' => $label]);
                // The e-mail in the text of any row (an account as the target of an action).
                $changed += DB::table($table)->where('description', 'like', '%' . $email . '%')
                    ->update(['description' => DB::raw('SUBSTR(REPLACE(description, ' . DB::getPdo()->quote($email) . ', ' . DB::getPdo()->quote($label) . '), 1, ' . self::DESCRIPTION_MAX . ')')]);
                $changed += self::replaceIn($table, 'context_data', $email, $label);
            }
            $changed += self::replaceIn((new CoreSecurityEvent())->getTable(), 'context_data', $email, $label);
        } catch (Throwable $e) {
            Log::error('Removing a deleted account from the audit logs failed', ['user_id' => $id, 'error' => $e::class]);
        }

        return $changed;
    }

    /**
     * @description Replaces the e-mail in a text column (JSON of the details) of the rows holding it.
     * @param string $table Table.
     * @param string $column Column.
     * @param string $email E-mail.
     * @param string $label Replacement.
     * @return int Changed rows.
     */
    private static function replaceIn(string $table, string $column, string $email, string $label): int
    {
        return DB::table($table)->where($column, 'like', '%' . $email . '%')
            ->update([$column => DB::raw("REPLACE({$column}, " . DB::getPdo()->quote($email) . ', ' . DB::getPdo()->quote($label) . ')')]);
    }

    /**
     * @description Tables of the core log and of the logs of the registered applications.
     * @return array<int, string>
     */
    private static function logTables(): array
    {
        $tables = [(new CoreLog())->getTable()];
        foreach (AppRegistry::logModels() as $model) {
            if (is_string($model) && class_exists($model)) {
                $tables[] = (new $model())->getTable();
            }
        }

        return array_values(array_unique($tables));
    }
}
