<?php

/**
 * @file CartReminders.php
 * @path app/Apps/Shop/Services/CartReminders.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reminder of an unfinished purchase: one e-mail a day later, only to who asked for it in the checkout. An order or a refusal deletes it at once.
 * @dependencies ShopCartReminder, ShopCartReminderMail, ShopFeatures
 * @security Section 7 of the Czech Act No. 480/2004 Coll.: only with a prior consent, marked as a commercial message, with the sender and a simple way to refuse.
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Mail\ShopCartReminderConfirmMail;
use App\Apps\Shop\Mail\ShopCartReminderMail;
use App\Apps\Shop\Models\ShopCartReminder;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Support\ShopFeatures;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

final class CartReminders
{
    /** @var int Hours of silence before the reminder - a day, so that it comes at the time the customer was shopping. */
    public const AFTER_HOURS = 24;

    /** @var int The oldest cart that is still reminded, and the time to confirm the address; a longer outage must not send old ones. */
    private const NOT_AFTER_HOURS = 72;

    /** @var int Confirmation e-mails to one address in a day, and from one IP address in an hour - nobody can flood a foreign mailbox. */
    private const MAILS_TO_ADDRESS = 3;
    private const MAILS_FROM_IP = 10;

    /**
     * @description Stores the wish of the customer with the present cart. A new one waits until the owner of the mailbox confirms it by the link of an e-mail;
     *   a changed cart of the same page keeps the confirmation. Who has got a reminder lately gets no other one.
     * @param string $email Address.
     * @param array<int, array{product_id: int, product_variant_id?: ?int, quantity: int}> $items The cart.
     * @param string $lang Language of the page.
     * @param string|null $replaces Secret of the last answer to the same page.
     * @param string $ip IP address of the customer.
     * @return array{token: string, confirmed: bool} Secret to take the wish back. The same answer for every address - nobody learns who has a reminder;
     *   `confirmed` is told only to the page that holds the secret of the wish.
     */
    public static function ask(string $email, array $items, string $lang, ?string $replaces, string $ip): array
    {
        $email = mb_strtolower($email);
        $values = ['lang' => $lang, 'items' => array_map(fn (array $item) => ['product_id' => (int) $item['product_id'], 'product_variant_id' => ($item['product_variant_id'] ?? null) ? (int) $item['product_variant_id'] : null, 'quantity' => (int) $item['quantity']], array_values($items))];
        $own = $replaces ? ShopCartReminder::where('token_hash', self::hash($replaces))->first() : null;
        if ($own && $own->email === $email) {
            $own->forceFill($values + ['updated_at' => now()])->save();

            return ['token' => $replaces, 'confirmed' => $own->confirmed_at !== null];
        }
        // Another address of the same page: the first one (perhaps with a typo) is not kept.
        $own?->delete();
        [$token, $confirmation] = [Str::random(40), Str::random(40)];
        if (!ShopCartReminder::where('email', $email)->whereNotNull('sent_at')->exists()) {
            ShopCartReminder::updateOrCreate(['email' => $email], $values + [
                'token_hash' => self::hash($token), 'confirm_hash' => self::hash($confirmation), 'consent_at' => now(), 'confirmed_at' => null,
            ]);
            if (self::mayWrite($email, $ip)) {
                Mail::to($email)->queue(new ShopCartReminderConfirmMail($confirmation, $lang));
            }
        }

        return ['token' => $token, 'confirmed' => false];
    }

    /**
     * @description The owner of the mailbox opened the link of the confirmation; opening it again changes nothing.
     * @param string $token Secret of the e-mail.
     * @return bool False = the wish was taken back, is too old, or the purchase was finished.
     */
    public static function confirm(string $token): bool
    {
        $reminder = ShopCartReminder::where('confirm_hash', self::hash($token))->first();
        if ($reminder && !$reminder->confirmed_at) {
            $reminder->update(['confirmed_at' => now()]);
        }

        return $reminder !== null;
    }

    /**
     * @description The customer does not want it any more, or the address is to be forgotten.
     * @param string $token Secret of the page or of the e-mail.
     * @return void
     */
    public static function forget(string $token): void
    {
        ShopCartReminder::where('token_hash', self::hash($token))->delete();
    }

    /**
     * @description The purchase was finished, or the person was erased.
     * @param string|null $email Address.
     * @return void
     */
    public static function done(?string $email): void
    {
        if ($email) {
            ShopCartReminder::where('email', mb_strtolower($email))->delete();
        }
    }

    /**
     * @description The cart of a link, for another device.
     * @param string $token Secret of the e-mail.
     * @return array<int, array{product_id: int, product_variant_id: ?int, quantity: int}> [] = unknown.
     */
    public static function cart(string $token): array
    {
        return ShopCartReminder::where('token_hash', self::hash($token))->first()?->items ?? [];
    }

    /**
     * @description Sends the reminders that are due. When the part is switched off, the waiting ones are deleted.
     * @return int Number of e-mails.
     */
    public function run(): int
    {
        if (!ShopFeatures::on(ShopFeatures::CART_REMINDERS)) {
            ShopCartReminder::whereNull('sent_at')->delete();

            return 0;
        }
        $count = 0;
        ShopCartReminder::whereNull('sent_at')->where('updated_at', '<', now()->subHours(self::NOT_AFTER_HOURS))->delete();
        ShopCartReminder::whereNull('sent_at')->whereNotNull('confirmed_at')->where('updated_at', '<=', now()->subHours(self::AFTER_HOURS))->eachById(function (ShopCartReminder $reminder) use (&$count): void {
            $goods = self::goods($reminder);
            // Nothing of it can be bought any more, or the purchase was finished (the wish came at the same moment as the order).
            if (!$goods || ShopOrder::withTrashed()->where('customer_email', $reminder->email)->where('created_at', '>=', $reminder->consent_at)->exists()) {
                $reminder->delete();

                return;
            }
            // The database knows only the hash, so the e-mail gets a new secret.
            $token = Str::random(40);
            $reminder->update(['token_hash' => self::hash($token), 'sent_at' => now()]);
            Mail::to($reminder->email)->queue(new ShopCartReminderMail($goods, $token, $reminder->lang));
            $count++;
        });

        return $count;
    }

    /**
     * @description Goods of the cart that can be bought now, with the names in the language of the customer.
     * @param ShopCartReminder $reminder Reminder.
     * @return array<int, array{name: string, quantity: int}>
     */
    private static function goods(ShopCartReminder $reminder): array
    {
        $products = ShopProduct::onSale()->with('variants')->findMany(array_column($reminder->items, 'product_id'))->keyBy('id');

        return array_values(array_filter(array_map(function (array $item) use ($products, $reminder): ?array {
            $product = $products->get($item['product_id']);
            $variant = $item['product_variant_id'] ? $product?->variants->firstWhere('id', $item['product_variant_id']) : null;
            if (!$product || ($item['product_variant_id'] && !$variant) || ($variant ?? $product)->stock_quantity < 1) {
                return null;
            }

            return ['name' => $product->textIn('name', $reminder->lang) . ($variant ? ' – ' . $variant->textIn('variant_name', $reminder->lang) : ''), 'quantity' => $item['quantity']];
        }, $reminder->items)));
    }

    /** @description Whether one more confirmation may be sent now; it is counted. */
    private static function mayWrite(string $email, string $ip): bool
    {
        [$toAddress, $fromIp] = ['shop-reminder-to:' . sha1($email), "shop-reminder-from:{$ip}"];
        if (RateLimiter::tooManyAttempts($toAddress, self::MAILS_TO_ADDRESS) || RateLimiter::tooManyAttempts($fromIp, self::MAILS_FROM_IP)) {
            return false;
        }
        RateLimiter::hit($toAddress, 86400);
        RateLimiter::hit($fromIp, 3600);

        return true;
    }

    /** @description What the database keeps of a secret. */
    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
