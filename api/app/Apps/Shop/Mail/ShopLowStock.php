<?php

/**
 * @file ShopLowStock.php
 * @path app/Apps/Shop/Mail/ShopLowStock.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail to the shop about goods that are running out. Czech with English, like the other e-mails for the shop.
 * @dependencies view shop::emails.low-stock
 */

namespace App\Apps\Shop\Mail;

use App\Support\Mail\CompanyContactInfo;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ShopLowStock extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param array<int, array{name: string, pieces: int}> $rows Goods that are new here.
     * @param int $count Number of all new ones.
     * @param int $all Number of all goods with low stock.
     */
    public function __construct(public array $rows, public int $count, public int $all) {}

    /** @description Subject. @return Envelope */
    public function envelope(): Envelope
    {
        return new Envelope(subject: "Dochází zboží ({$this->count}) / Goods running out");
    }

    /**
     * @description The list and the link to the products with low stock.
     * @return Content
     */
    public function content(): Content
    {
        return new Content(view: 'shop::emails.low-stock', with: array_merge(CompanyContactInfo::get(), ['url' => rtrim((string) config('app.frontend_url'), '/') . '/admin/shop/products?preset=low_stock']));
    }
}
