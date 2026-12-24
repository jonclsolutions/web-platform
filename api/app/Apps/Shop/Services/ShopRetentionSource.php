<?php
/**
 * @file ShopRetentionSource.php
 * @path app/Apps/Shop/Services/ShopRetentionSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Retention of the e-shop module: the settled withdrawals from the contract
 * (`shop_withdrawals`, 3 years after settling) and its audit log (deleted by the core
 * `audit_logs` retention). Orders and customers are NOT deleted automatically - accounting periods
 * apply; a customer is anonymised by hand (GDPR erasure). Registered in ShopApp::retentionSources().
 * @dependencies ShopLog, ShopWithdrawal.
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\ShopApp;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopWithdrawal;
use App\Services\Retention\RetentionSource;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final class ShopRetentionSource implements RetentionSource
{
    /** @description Data key of the withdrawals from the contract. */
    public const WITHDRAWALS = 'shop_withdrawals';

    /** @description Default period after settling: 3 years, the general limitation period (§ 629 of the Czech Civil Code). */
    public const DEFAULT_DAYS = 1095;

    /** @description See RetentionSource::defaults(). */
    public function defaults(): array
    {
        return [self::WITHDRAWALS => self::DEFAULT_DAYS];
    }

    /**
     * @description See RetentionSource::purge() - deletes the settled withdrawals; an open one stays,
     *   the shop still has to act on it.
     */
    public function purge(string $key, Carbon $cutoff): int
    {
        if ($key !== self::WITHDRAWALS) {
            throw new InvalidArgumentException("Unknown e-shop retention key: {$key}");
        }

        return ShopWithdrawal::where('status', ShopWithdrawal::STATUS_RESOLVED)->where('resolved_at', '<', $cutoff)->delete();
    }

    /** @description See RetentionSource::auditLogModels(). */
    public function auditLogModels(): array
    {
        return [ShopLog::class];
    }

    /** @description See RetentionSource::cleanUp(). */
    public function cleanUp(): array
    {
        return [];
    }
}
