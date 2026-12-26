<?php

/**
 * @file ShopCartReminder.php
 * @path app/Apps/Shop/Models/ShopCartReminder.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A reminder of an unfinished purchase the customer asked for in the checkout.
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $email Address, each only once.
 * @property string $token_hash SHA-256 of the secret of the links.
 * @property string|null $confirm_hash SHA-256 of the secret of the confirmation e-mail.
 * @property array<int, array{product_id: int, product_variant_id: ?int, quantity: int}> $items The cart.
 * @property string $lang Language of the page.
 * @property \Illuminate\Support\Carbon $consent_at When the customer asked for it.
 * @property \Illuminate\Support\Carbon|null $confirmed_at When the owner of the mailbox confirmed it; without it nothing is sent.
 * @property \Illuminate\Support\Carbon|null $sent_at When it was sent.
 */
class ShopCartReminder extends Model
{
    /** @var string */
    protected $table = 'shop_cart_reminders';

    /** @var array<int, string> */
    protected $fillable = ['email', 'token_hash', 'confirm_hash', 'items', 'lang', 'consent_at', 'confirmed_at', 'sent_at'];

    /** @var array<int, string> */
    protected $hidden = ['token_hash', 'confirm_hash'];

    /** @var array<string, string> */
    protected $casts = ['items' => 'array', 'consent_at' => 'datetime', 'confirmed_at' => 'datetime', 'sent_at' => 'datetime'];
}
