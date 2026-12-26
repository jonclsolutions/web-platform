<?php
/**
 * @file ShopPaymentMethod.php
 * @path app/Apps/Shop/Models/ShopPaymentMethod.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model representing available payment options for the shop.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - its own history (RecordHistory).
 */

namespace App\Apps\Shop\Models;

use App\Apps\Shop\Support\BankAccount;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Support\CurrencyPrices;
use App\Support\Audit\Secrets;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use App\Apps\Shop\Models\Concerns\HasTranslations;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasEditVersion;
use App\Models\Concerns\HasHistory;

/**
 * @description Manages payment configurations, including bank details for manual payments and provider flags.
 * * @property string $code Internal code for the payment method.
 * @property array<string, mixed>|null $config Settings of the payment gateway with its secret keys - stored encrypted, never sent to a browser (ShopPaymentMethodResource says only that they are set).
 * @property bool $is_active Toggle for method availability in checkout.
 */
class ShopPaymentMethod extends Model
{
    use SoftDeletes, HasAuthorship, HasHistory, HasEditVersion, HasTranslations;

    /** @description Texts in the other languages of the e-shop (field => characters) and the ones with line breaks (HasTranslations). */
    public const TRANSLATED = ['name' => 100, 'description' => 1000];
    public const MULTILINE = ['description'];

    /**
     * @description Settings of the gateway hold its secret keys: the audit log notes only that they
     *   changed, also the copy of the request (App\Support\Audit\ModelChanges, LogsActivity).
     */
    public const AUDIT_MASKED = ['config'];

    /**
     * @description Codes of the bank transfers (the fixed set of data/shop_payment_methods.php) -
     *   the orders the customer pays later: payment details in the e-mails, reminder and
     *   automatic cancellation when unpaid (UnpaidOrders, audit B-04).
     */
    public const BANK_TRANSFER_CODES = ['bank_transfer_cz', 'bank_transfer_sepa'];

    /**
     * @description Codes of the payments made online right after the order - an unpaid order is cancelled in
     *   hours, not days (UnpaidOrders).
     */
    public const ONLINE_CODES = ['stripe_card', 'apple_pay', 'google_pay', 'paypal'];

    /** @description The method paid through the gateway (OnlinePayments); its page offers Apple Pay and Google Pay by itself. */
    public const STRIPE = 'stripe_card';

    /**
     * @description The smallest amounts the gateway takes (docs.stripe.com/currencies).
     */
    private const ONLINE_MINIMUM = ['EUR' => 0.5, 'CZK' => 15, 'PLN' => 2, 'HUF' => 175, 'RON' => 2, 'SEK' => 3, 'DKK' => 2.5];

    /** @description Codes of the payments in cash: to the courier / in the store. */
    public const CASH_ON_DELIVERY = 'cash_on_delivery';
    public const CASH = 'cash';

    /**
     * @description The only payments that may have a fee. A fee for a card, a wallet or a transfer is
     *   forbidden (§ 254 of the Czech Payment System Act, Directive (EU) 2015/2366 Art. 62 (4)).
     */
    public const FEE_CODES = [self::CASH_ON_DELIVERY, self::CASH];

    /**
     * @var string The table associated with the model.
     */
    protected $table = 'shop_payment_methods';

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    protected $fillable = [
        'code',
        'name',
        'image_path',
        'description',
        'price',
        'provider',
        'is_external',
        'bank_account_number',
        'bank_account_code',
        'bank_iban',
        'bank_swift_bic',
        'variable_symbol_type',
        'is_active',
        'sort_order',
        'config',
        'currencies',
        'currency_prices',
        'rounds_cash',
    ];

    /**
     * @var array<string, string> The attributes that should be cast to native types.
     */
    protected $casts = [
        'is_active' => 'boolean',
        'is_external' => 'boolean',
        'rounds_cash' => 'boolean',
        'price' => 'decimal:2',
        'sort_order' => 'integer',
        'config' => 'encrypted:array',
        'currencies' => 'array',
        'currency_prices' => CurrencyPrices::class,
        'webhook_ok_at' => 'datetime',
        'webhook_failed_at' => 'datetime',
    ];

    /**
     * @description Whether the gateway has its keys - at least one secret of the settings is filled in
     *   (a prepared structure with empty keys is not a setting).
     * @return bool
     */
    public function hasGatewayKeys(): bool
    {
        return collect(Arr::dot($this->config ?? []))
            ->contains(fn ($value, $key) => $value !== null && $value !== '' && $value !== [] && Secrets::isName((string) $key));
    }

    /**
     * @description Own fee of the payment in a currency; 0 for the payments that must be free.
     * @param string $currency Currency code.
     * @return float|null Null = the fee is not filled in for the currency.
     */
    private function ownFeeIn(string $currency): ?float
    {
        if (!in_array($this->code, self::FEE_CODES, true) || (float) $this->price <= 0) {
            return 0.0;
        }

        return $currency === Currencies::BASE ? (float) $this->price : (isset($this->currency_prices[$currency]) ? (float) $this->currency_prices[$currency] : null);
    }

    /**
     * @description Whether an order in the currency can be paid this way (allowed for it, the fee known).
     * @param string $currency Currency code.
     * @return bool
     */
    public function availableIn(string $currency): bool
    {
        return (empty($this->currencies) || in_array($currency, $this->currencies, true)) && $this->ownFeeIn($currency) !== null;
    }

    /**
     * @description Fee of this payment with a shipping method: its own one, for cash on delivery plus the
     *   fee of the carrier.
     * @param ShopShippingMethod|null $shipping Shipping method of the order.
     * @param string $currency Currency of the order.
     * @return float
     */
    public function feeWith(?ShopShippingMethod $shipping, string $currency = Currencies::BASE): float
    {
        return (float) $this->ownFeeIn($currency) + ($this->code === self::CASH_ON_DELIVERY ? (float) $shipping?->amountIn('cod_price', $currency) : 0.0);
    }

    /**
     * @description Whether the whole order is rounded to the nearest coin: only cash in CZK (Section 3 of the Czech Act No. 634/1992 Coll.); a card and a
     *   transfer are paid exactly.
     * @param string $currency Currency of the order.
     * @return bool
     */
    public function rounds(string $currency): bool
    {
        return $currency === 'CZK' && $this->rounds_cash && in_array($this->code, self::FEE_CODES, true);
    }

    /**
     * @description Whether the method is a bank transfer (see BANK_TRANSFER_CODES).
     * @return bool
     */
    public function isBankTransfer(): bool
    {
        return in_array($this->code, self::BANK_TRANSFER_CODES, true);
    }

    /** @description Codes of the answers when a method cannot be saved this way. */
    public const NOT_READY = 'SHOP_PAYMENT_NOT_READY';
    public const WRONG_ACCOUNT = 'SHOP_BANK_ACCOUNT_INVALID';
    public const NO_KEYS = 'SHOP_STRIPE_KEYS_MISSING';
    public const UNSUPPORTED = 'SHOP_PAYMENT_UNSUPPORTED';

    /**
     * @description Whether customers can really pay this way: a bank transfer needs somewhere to send the money, the gateway its
     *   keys. Apple Pay and Google Pay are a part of the card payment, PayPal is not connected.
     * @return bool
     */
    public function isReady(): bool
    {
        return match (true) {
            $this->isBankTransfer() => trim((string) $this->bank_account_number) !== '' || trim((string) $this->bank_iban) !== '',
            $this->code === self::STRIPE => !empty($this->config['secret_key']) && !empty($this->config['webhook_secret']),
            default => !$this->isOnline(),
        };
    }

    /**
     * @description Whether it is paid right after the order at a gateway (see ONLINE_CODES).
     * @return bool
     */
    public function isOnline(): bool
    {
        return in_array($this->code, self::ONLINE_CODES, true);
    }

    /**
     * @description Whether an amount can be paid this way: the gateway takes nothing under its minimum. A free order (0) can be
     *   sent with any payment, there is nothing to pay.
     * @param float $amount Amount of the order.
     * @param string $currency Currency.
     * @return bool
     */
    public function takes(float $amount, string $currency): bool
    {
        return $amount <= 0 || !$this->isOnline() || $amount >= (self::ONLINE_MINIMUM[$currency] ?? 0.5);
    }

    /**
     * @description Mode of the gateway by its key.
     * @return string|null test / live, null = no key.
     */
    public function gatewayMode(): ?string
    {
        $key = (string) ($this->config['secret_key'] ?? '');

        return $key === '' ? null : (str_contains($key, '_test_') ? 'test' : 'live');
    }

    /**
     * @description Why the method cannot be saved with its present values: a wrong number of the Czech account, or switched on
     *   without what customers need to pay.
     * @return array{0: string, 1: string}|null Code and message, null = fine.
     */
    public function problem(): ?array
    {
        $account = trim((string) $this->bank_account_number);
        if ($this->code === 'bank_transfer_cz' && $account !== '' && !BankAccount::isCzech($account, trim((string) $this->bank_account_code))) {
            return [self::WRONG_ACCOUNT, 'The number of the account or the code of the bank is not valid.'];
        }

        if (!$this->is_active || $this->isReady()) {
            return null;
        }

        return match (true) {
            $this->code === self::STRIPE => [self::NO_KEYS, 'The card payment cannot be switched on without the keys of the gateway.'],
            $this->isOnline() => [self::UNSUPPORTED, 'This payment is not connected.'],
            default => [self::NOT_READY, 'The method cannot be switched on until its payment details are filled in.'],
        };
    }

    /**
     * @description Methods the shop offers now: switched on and ready.
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function offered(): \Illuminate\Support\Collection
    {
        return self::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get()->filter(fn (self $method) => $method->isReady())->values();
    }

    /**
     * @description Payment details of a bank transfer for the e-mails of an order: account
     *   (number / bank code), IBAN, SWIFT / BIC and the variable symbol of `variable_symbol_type`
     *   (see variableSymbol()); only the filled ones. Empty for other methods or without an
     *   account / IBAN.
     * @param ShopOrder $order The order to pay.
     * @return array<string, string> label key (ShopOrderEmailTemplate) => value
     */
    public function paymentDetails(ShopOrder $order): array
    {
        $account = trim((string) $this->bank_account_number);
        $iban = trim((string) $this->bank_iban);
        if (!$this->isBankTransfer() || ($account === '' && $iban === '')) {
            return [];
        }
        $code = trim((string) $this->bank_account_code);

        return array_filter([
            'label_account'         => $account !== '' ? $account . ($code !== '' ? '/' . $code : '') : '',
            'label_iban'            => $iban,
            'label_swift'           => trim((string) $this->bank_swift_bic),
            'label_variable_symbol' => $this->variableSymbol($order),
        ], fn (string $value) => $value !== '');
    }

    /**
     * @description Variable symbol of an order (digits only, at most 10): `order_number` - the order
     *   number (YYYYMM + 4 digits); `phone_number` - the digits of the buyer's phone, a longer one
     *   (with the country code) shortened to its last 9 digits (the national number of CZ / SK);
     *   `none` - none ('').
     * @param ShopOrder $order The order.
     * @return string
     */
    public function variableSymbol(ShopOrder $order): string
    {
        $digits = match ($this->variable_symbol_type) {
            'order_number' => preg_replace('/\D/', '', (string) $order->order_number),
            'phone_number' => preg_replace('/\D/', '', (string) ($order->contact()['phone'] ?? '')),
            default        => '',
        };

        return strlen($digits) > 10 ? substr($digits, -9) : $digits;
    }
}
