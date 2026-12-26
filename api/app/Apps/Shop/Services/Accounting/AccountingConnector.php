<?php

/**
 * @file AccountingConnector.php
 * @path app/Apps/Shop/Services/Accounting/AccountingConnector.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A way the documents get to the accounting. A program with an API of its own is connected by a new class of this kind.
 * @note To add a program: a class with this interface, its line in Accounting::CONNECTORS, a choice in the window of the settings (`accounting`) and a test. Keys to a foreign API belong
 *   to an encrypted column, never to the settings that go to the browser.
 * @dependencies ShopInvoice, InvoiceSettings
 */

namespace App\Apps\Shop\Services\Accounting;

use App\Apps\Shop\Models\ShopInvoice;
use App\Apps\Shop\Support\InvoiceSettings;

interface AccountingConnector
{
    /** @description Key stored in the settings (`accounting`). */
    public static function key(): string;

    /** @description Whether everything it needs is filled in. */
    public function isReady(InvoiceSettings $settings): bool;

    /**
     * @description Hands over one document. It may come twice after a failure, so the other side has to know it by its number.
     * @param ShopInvoice $invoice Document.
     * @param InvoiceSettings $settings Settings.
     * @return void
     * @throws \Throwable It was not taken over; the document is tried again later.
     */
    public function send(ShopInvoice $invoice, InvoiceSettings $settings): void;
}
