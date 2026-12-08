<?php
/**
 * @file ShopLog.php
 * @path app/Apps/Shop/Models/ShopLog.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Audit log of the e-shop (shop_logs): catalogue, orders, payments, customers, coupons,
 *   shipping and payment methods, texts of the e-shop; its own event types of the changes of data
 *   (changeEvents).
 * @dependencies AuditLog (columns, casts, author).
 */

namespace App\Apps\Shop\Models;

use App\Models\Core\AuditLog;

final class ShopLog extends AuditLog
{
    /** @var string Table of the log. */
    protected $table = 'shop_logs';

    /**
     * @description Changes of data of the e-shop with their own event types: a payment, an unpaid
     *   order cancelled in time, an anonymised customer (not a payment reminder - an e-mail only).
     */
    public const SHOP_CHANGE_EVENTS = ['payment', 'auto_cancel', 'anonymize'];

    /**
     * @description The shared changes and those of the e-shop.
     * @return array<int, string>
     */
    public static function changeEvents(): array
    {
        return [...parent::CHANGE_EVENTS, ...self::SHOP_CHANGE_EVENTS];
    }
}
