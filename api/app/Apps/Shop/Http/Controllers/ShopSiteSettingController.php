<?php
/**
 * @file ShopSiteSettingController.php
 * @path app/Apps/Shop/Http/Controllers/ShopSiteSettingController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages e-shop maintenance mode - toggling storefront/checkout availability
 * and the customer-facing maintenance message, with mandatory password re-confirmation
 * for the write action and a public read-only endpoint for the storefront. Also the editable
 * texts of the order confirmation e-mail (per language, ShopOrderEmailTemplate) and the deadlines
 * of the unpaid bank-transfer orders (UnpaidOrders).
 * @note The confirmation password is checked by PasswordGuard - the lock after 5 wrong passwords
 *   is shared with every own-password check of the account (security audit 2026-11-30, A-01).
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Models\ShopLog;
use App\Http\Controllers\Api\TranslationController;
use App\Support\I18n\I18nText;
use App\Apps\Shop\Services\SalesAbroad;
use App\Apps\Shop\Services\UnpaidOrders;
use App\Apps\Shop\Support\CountryVat;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Support\InvoiceSettings;
use App\Apps\Shop\Support\Refusal;
use App\Apps\Shop\Support\ShopFeatures;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use App\Support\Auth\PasswordGuard;
use App\Support\Realtime\AdminAudience;
use App\Support\Realtime\Realtime;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * @description Controller responsible for e-shop-wide maintenance status settings.
 * @note Uses Cache invalidation (`site_setting_active_shop`) so `CheckShopActive`
 * middleware and the public status endpoint react instantly to configuration changes.
 */
class ShopSiteSettingController extends Controller
{
    use LogsActivity;

    /**
     * @description Cache key shared with `CheckShopActive` middleware - must stay in sync.
     */
    private const CACHE_KEY = 'site_setting_active_shop';

    /** @description Maximum characters per language of the template texts. */
    private const TEMPLATE_LIMITS = ['subject' => 150, 'title' => 150, 'intro' => 2000, 'outro' => 2000];
    private const LABEL_LIMIT = 200;
    private const WITHDRAWAL_LIMIT = 1500;
    /** @description Highest deadline of the unpaid orders in days (the column is a tiny integer). */
    private const UNPAID_DAYS_MAX = 60;

    /** @description Highest deadline of an unpaid online payment in hours (a week). */
    private const UNPAID_HOURS_MAX = 168;

    /**
     * Retrieves the current shop settings or creates defaults if none exist.
     *
     * @return JsonResponse
     */
    public function show(): JsonResponse
    {
        $settings = ShopSiteSetting::first() ?? ShopSiteSetting::create([
            'is_shop_active'      => true,
            // null = the maintenance page shows its own translated text (the admin writes one when switching off)
            'maintenance_message' => null,
        ]);

        return $this->respond($settings);
    }

    /**
     * Public, unauthenticated read of the shop's current availability status and message.
     * Used by the storefront (`shop/public/settings`) to render the maintenance page.
     *
     * @return JsonResponse
     */
    public function publicShow(): JsonResponse
    {
        $settings = ShopSiteSetting::first();

        return $this->respond([
            'is_shop_active'      => (bool) ($settings->is_shop_active ?? true),
            'maintenance_message' => $settings->maintenance_message ?? null,
            // Currencies the visitor may choose, the default one first.
            'currencies'          => Currencies::shown(),
            'max_per_item'        => $settings->max_per_item ?? null,
            // Whether the prices are with VAT, and whether there is a field for a discount code.
            'vat_payer'           => (bool) ($settings->is_vat_payer ?? true),
            'coupons'             => ShopFeatures::on(ShopFeatures::COUPONS),
            'favorites'           => ShopFeatures::on(ShopFeatures::FAVORITES),
            // The checkout offers a reminder of an unfinished purchase.
            'cart_reminders'      => ShopFeatures::on(ShopFeatures::CART_REMINDERS),
            // The customer gets the invoice by e-mail (the checkout says so).
            'invoices_by_email'   => ($invoices = new InvoiceSettings($settings))->isAutomatic() && $invoices->sends(),
        ]);
    }

    /**
     * @description Settings of the sale: currencies the customers may choose and the one they see first, VAT by the country
     *   of the customer with its rates, and the sales to the other EU countries against the yearly limit.
     * @return JsonResponse 200 {currencies, default_currency, supported_currencies, oss_enabled, vat_rates, sales_abroad, max_per_item, new_order_email}.
     */
    public function showSales(): JsonResponse
    {
        $shown = Currencies::shown();

        return $this->respond([
            'currencies'           => $shown,
            'default_currency'     => $shown[0],
            'supported_currencies' => Currencies::SUPPORTED,
            'vat_payer'            => (bool) (ShopSiteSetting::first()->is_vat_payer ?? true),
            'oss_enabled'          => (bool) ShopSiteSetting::first()?->oss_enabled,
            'vat_rates'            => CountryVat::rates(),
            'sales_abroad'         => SalesAbroad::overview(),
            'max_per_item'         => ShopSiteSetting::first()?->max_per_item,
            'new_order_email'      => ShopSiteSetting::first()?->new_order_email,
            'low_stock_email'      => ShopSiteSetting::first()?->low_stock_email,
        ]);
    }

    /**
     * @description Saves the settings of the sale. Prices already filled in for a currency that is switched off stay
     *   stored; orders keep their currency.
     * @param Request $request {currencies (at least one), default_currency (one of them), oss_enabled?, vat_rates? (CountryVat::rules()), max_per_item?: null = no limit, new_order_email?, low_stock_email?: null = no e-mail}.
     * @return JsonResponse 200 showSales() | 422.
     */
    public function updateSales(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'currencies'       => 'required|array|min:1',
            'currencies.*'     => ['distinct', Rule::in(Currencies::SUPPORTED)],
            'default_currency' => ['required', 'string', Rule::in((array) $request->input('currencies'))],
            // Without a VAT registration there is no VAT of another country either.
            'oss_enabled'      => ['sometimes', 'boolean', Rule::when(!(ShopSiteSetting::first()->is_vat_payer ?? true), 'declined')],
            'max_per_item'     => 'sometimes|nullable|integer|min:1|max:10000',
            'new_order_email'  => 'sometimes|nullable|email|max:150',
            'low_stock_email'  => 'sometimes|nullable|email|max:150',
            ...CountryVat::rules('vat_rates'),
        ]);
        $settings = ShopSiteSetting::first() ?? new ShopSiteSetting(['is_shop_active' => true]);
        $settings->fill($validated)->save();
        $this->logAction($request, ShopLog::class, 'update', 'Shop', 'Updated the settings of the sale: ' . implode(', ', $validated['currencies']) . ($settings->oss_enabled ? '; VAT by country' : ''), $settings->id, 'ShopSiteSetting');

        return $this->showSales();
    }

    /**
     * @description Kind of the e-shop: the parts it uses, whether the seller is a VAT payer, the ready kinds to choose from.
     * @return JsonResponse 200 {features: [{key, on, uses, needs}], presets, vat_payer}.
     */
    public function showKind(): JsonResponse
    {
        return $this->respond([
            'features'  => array_map(fn (string $key) => ['key' => $key, 'on' => ShopFeatures::on($key), 'uses' => ShopFeatures::uses($key), 'needs' => ShopFeatures::NEEDS[$key] ?? null], array_keys(ShopFeatures::PAGES)),
            'presets'   => ShopFeatures::PRESETS,
            'vat_payer' => (bool) (ShopSiteSetting::first()->is_vat_payer ?? true),
        ]);
    }

    /**
     * @description Saves the kind of the e-shop. Data of a part that is switched off stay; a part something still depends on cannot be switched off.
     *   Orders already placed keep the VAT they were sold with.
     * @param Request $request {off: parts that are not used, vat_payer}.
     * @return JsonResponse 200 showKind() | 422 SHOP_FEATURE_USED {used}, SHOP_COMPANY_INCOMPLETE.
     */
    public function updateKind(Request $request): JsonResponse
    {
        $data = $request->validate([
            'off'       => 'present|array',
            'off.*'     => ['string', 'distinct', Rule::in(array_keys(ShopFeatures::PAGES))],
            'vat_payer' => 'required|boolean',
        ]);
        $data['off'] = ShopFeatures::withDependent($data['off']);
        if ($used = ShopFeatures::blockedBy($data['off'])) {
            throw Refusal::because('SHOP_FEATURE_USED', 'off', 'Something still depends on a part that is to be switched off.', ['used' => $used]);
        }
        $settings = ShopSiteSetting::first() ?? new ShopSiteSetting(['is_shop_active' => true]);
        DB::transaction(function () use ($settings, $data): void {
            $settings->fill(['switched_off' => array_values($data['off']), 'is_vat_payer' => $data['vat_payer']] + ($data['vat_payer'] ? [] : ['oss_enabled' => false]))->save();
            if (in_array(ShopFeatures::MANUFACTURERS, $data['off'], true)) {
                ShopFeatures::giveGoodsToOwnManufacturer();
            }
        });
        $this->logAction($request, ShopLog::class, 'update', 'Shop', 'Kind of the e-shop - switched off: ' . (implode(', ', $data['off']) ?: 'nothing') . '; ' . ($data['vat_payer'] ? 'VAT payer' : 'no VAT payer'), $settings->id, 'ShopSiteSetting');
        // The menu of everybody who is signed in follows at once.
        Realtime::signal('auth.permissions.changed', [], AdminAudience::app('shop'));

        return $this->showKind();
    }

    /**
     * @description Currencies the forms of prices need (products, shipping, payments, coupons, orders).
     * @return JsonResponse 200 {currencies, vat_payer}.
     */
    public function currencies(): JsonResponse
    {
        return $this->respond(['currencies' => Currencies::shown(), 'vat_payer' => (bool) (ShopSiteSetting::first()->is_vat_payer ?? true)]);
    }

    /**
     * Updates shop maintenance status, with mandatory password confirmation for security.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirm_password'    => 'required|string',
            'is_shop_active'      => 'sometimes|boolean',
            'maintenance_message' => 'sometimes|nullable|string|max:500',
        ]);

        // Route is behind auth:sanctum + permission - a user is always present.
        $auth = $request->user();

        // Own password with the shared lock of every own-password check (PasswordGuard, audit
        // 2026-11-30 A-01): 5 wrong passwords → 429 for 15 minutes, each one a security event.
        if ($locked = PasswordGuard::lockout($auth)) {
            return $locked;
        }
        if (!PasswordGuard::verify($request, $auth, $validated['confirm_password'], 'shop-maintenance')) {
            $this->logAction(
                $request,
                ShopLog::class,
                'unauthorized_maintenance_toggle_attempt',
                'Shop',
                "UNAUTHORIZED attempt to toggle shop maintenance status by {$auth->user_email}. Incorrect password provided.",
                null,
                'ShopSiteSetting'
            );

            return response()->json(['message' => 'Invalid confirmation password.'], 403);
        }

        $settings = ShopSiteSetting::first() ?? new ShopSiteSetting();

        if (array_key_exists('is_shop_active', $validated)) {
            $settings->is_shop_active = $validated['is_shop_active'];
        }
        if (array_key_exists('maintenance_message', $validated)) {
            $settings->maintenance_message = $validated['maintenance_message'];
        }

        $settings->save();
        Cache::forget(self::CACHE_KEY);

        if (array_key_exists('is_shop_active', $validated)) {
            $statusText = $validated['is_shop_active'] ? 'ENABLED (Operational)' : 'DISABLED (Maintenance)';
            $this->logAction(
                $request,
                ShopLog::class,
                'maintenance_status_changed',
                'Shop',
                "User {$auth->user_email} changed e-shop status - {$statusText}.",
                $settings->id,
                'ShopSiteSetting'
            );
        }

        return $this->respond($settings);
    }

    /**
     * @description Editable texts of the order confirmation e-mail - subject / title / intro /
     *   outro (`{ lang: text }`) and the labels (`{ lang: { key: text } }`).
     * @return JsonResponse { data: { order_email_*_i18n, missing } }
     */
    public function showOrderEmailTemplate(): JsonResponse
    {
        return $this->respond($this->orderTemplate(ShopSiteSetting::first()));
    }

    /**
     * @description Saves the texts of the order confirmation e-mail (all languages at once; no
     *   password re-confirmation - only the permission of the route, editing a text is not
     *   sensitive). Only the languages of the e-shop and the known labels are kept; texts are
     *   plain text (tags removed, line breaks kept in intro / outro / ShopOrderEmailTemplate::MULTILINE), empty
     *   texts are dropped (the e-mail then uses the Czech one). Refused (422, `errors.missing`)
     *   while a Czech text is empty - Czech is the default language. A text over its limit is refused too
     *   (`errors.too_long`), it is never cut quietly in the middle of a sentence.
     * @param Request $request { order_email_*_i18n }.
     * @return JsonResponse { data: { order_email_*_i18n } }
     */
    public function updateOrderEmailTemplate(Request $request): JsonResponse
    {
        $request->validate(array_merge(
            array_fill_keys(ShopOrderEmailTemplate::FIELDS, 'sometimes|nullable|array|max:' . I18nText::MAX_LANGUAGES),
            ['order_email_labels_i18n.*' => 'nullable|array|max:' . count(ShopOrderEmailTemplate::DEFAULTS)],
        ));

        if ($tooLong = $this->tooLongTexts($request)) {
            return response()->json(['message' => 'Some texts are too long.', 'error_code' => 'SHOP_EMAIL_TEXT_LONG', 'errors' => ['too_long' => $tooLong]], 422);
        }
        $languages = TranslationController::languageCodes('shop') ?: ['cz'];
        $settings = ShopSiteSetting::first() ?? ShopSiteSetting::create(['is_shop_active' => true]);

        foreach (self::TEMPLATE_LIMITS as $field => $limit) {
            $key = "order_email_{$field}_i18n";
            if ($request->has($key)) {
                $settings->{$key} = I18nText::clean($request->input($key), $limit, in_array($field, ['intro', 'outro'], true), $languages);
            }
        }
        if ($request->has('order_email_labels_i18n')) {
            $labels = [];
            foreach ((array) $request->input('order_email_labels_i18n', []) as $lang => $texts) {
                if (!is_string($lang) || !in_array(strtolower($lang), $languages, true) || !is_array($texts)) {
                    continue;
                }
                foreach (array_keys(ShopOrderEmailTemplate::DEFAULTS) as $label) {
                    if (in_array($label, ShopOrderEmailTemplate::FLAT, true)) {
                        continue;
                    }
                    $long = in_array($label, ShopOrderEmailTemplate::MULTILINE, true);
                    // One text through the same clean-up as the texts per language (key = the language).
                    $clean = I18nText::clean([$lang => $texts[$label] ?? null], $long ? self::WITHDRAWAL_LIMIT : self::LABEL_LIMIT, $long);
                    if (($clean[strtolower($lang)] ?? '') !== '') {
                        $labels[strtolower($lang)][$label] = $clean[strtolower($lang)];
                    }
                }
            }
            $settings->order_email_labels_i18n = $labels;
        }
        if (($missing = ShopOrderEmailTemplate::missingDefaults($settings)) !== []) {
            return response()->json(['message' => ShopOrderEmailTemplate::MISSING_MESSAGE, 'errors' => ['missing' => $missing]], 422);
        }
        $settings->save();

        $this->logAction($request, ShopLog::class, 'update', 'Shop', 'Updated the order confirmation e-mail template.', $settings->id, 'ShopSiteSetting');

        return $this->respond($this->orderTemplate($settings));
    }

    /**
     * @description Texts of the e-mails over their limit.
     * @param Request $request { order_email_*_i18n }.
     * @return array<int, string> "shipped_intro (cz): 1630 / 1500".
     */
    private function tooLongTexts(Request $request): array
    {
        $found = [];
        $check = function (string $name, mixed $texts, int $limit) use (&$found): void {
            foreach ((array) $texts as $lang => $text) {
                if (is_string($text) && ($length = mb_strlen(trim($text))) > $limit) {
                    $found[] = "{$name} ({$lang}): {$length} / {$limit}";
                }
            }
        };
        foreach (self::TEMPLATE_LIMITS as $field => $limit) {
            $check($field, $request->input("order_email_{$field}_i18n"), $limit);
        }
        foreach ((array) $request->input('order_email_labels_i18n', []) as $lang => $labels) {
            foreach (array_intersect_key((array) $labels, ShopOrderEmailTemplate::DEFAULTS) as $label => $text) {
                $check($label, [$lang => $text], in_array($label, ShopOrderEmailTemplate::MULTILINE, true) ? self::WITHDRAWAL_LIMIT : self::LABEL_LIMIT);
            }
        }

        return $found;
    }

    /**
     * @description Deadlines of the unpaid bank-transfer orders (UnpaidOrders, audit B-04): days
     *   after the order to the payment reminder and to the automatic cancellation (0 = off).
     * @return JsonResponse { data: { unpaid_reminder_days, unpaid_cancel_days, unpaid_online_hours } }
     */
    public function showUnpaidOrders(): JsonResponse
    {
        return $this->respond($this->unpaidDeadlines(ShopSiteSetting::first()));
    }

    /**
     * @description Saves the deadlines of the unpaid orders and of the report of sent ones nobody has paid. Whole days 0-60 (an online
     *   payment: hours 0-168); with both on, the reminder comes before the cancellation. No password re-confirmation - only the permission
     *   of the route (like the e-mail texts).
     * @param Request $request { unpaid_reminder_days, unpaid_cancel_days, unpaid_online_hours?, sent_unpaid_days_cod?, sent_unpaid_days? }.
     * @return JsonResponse { data: { unpaid_reminder_days, unpaid_cancel_days, unpaid_online_hours } }
     */
    public function updateUnpaidOrders(Request $request): JsonResponse
    {
        $days = 'required|integer|min:0|max:' . self::UNPAID_DAYS_MAX;
        $validated = $request->validate([
            'unpaid_reminder_days' => $days,
            'unpaid_cancel_days'   => $days,
            'unpaid_online_hours'  => 'sometimes|required|integer|min:0|max:' . self::UNPAID_HOURS_MAX,
            'sent_unpaid_days_cod' => "sometimes|{$days}",
            'sent_unpaid_days'     => "sometimes|{$days}",
        ]);
        $reminder = (int) $validated['unpaid_reminder_days'];
        $cancel = (int) $validated['unpaid_cancel_days'];
        if ($reminder > 0 && $cancel > 0 && $reminder >= $cancel) {
            return response()->json([
                'message' => 'The reminder must come before the cancellation.',
                'errors'  => ['unpaid_reminder_days' => ['The reminder must come before the cancellation.']],
            ], 422);
        }

        $settings = ShopSiteSetting::first() ?? ShopSiteSetting::create(['is_shop_active' => true]);
        $settings->fill(['unpaid_reminder_days' => $reminder, 'unpaid_cancel_days' => $cancel] + $validated)->save();

        $this->logAction($request, ShopLog::class, 'update', 'Shop', "Updated the deadlines of unpaid orders: reminder {$reminder} d, cancellation {$cancel} d, online payment " . $this->unpaidDeadlines($settings)['unpaid_online_hours'] . ' h.', $settings->id, 'ShopSiteSetting');

        return $this->respond($this->unpaidDeadlines($settings));
    }

    /**
     * @description The deadlines of a settings row (the defaults without one).
     * @param ShopSiteSetting|null $settings The row.
     * @return array{unpaid_reminder_days: int, unpaid_cancel_days: int, unpaid_online_hours: int, sent_unpaid_days_cod: int, sent_unpaid_days: int}
     */
    private function unpaidDeadlines(?ShopSiteSetting $settings): array
    {
        return [
            'unpaid_reminder_days' => (int) ($settings->unpaid_reminder_days ?? 3),
            'unpaid_cancel_days'   => (int) ($settings->unpaid_cancel_days ?? 7),
            'unpaid_online_hours'  => (int) ($settings->unpaid_online_hours ?? UnpaidOrders::ONLINE_HOURS),
            'sent_unpaid_days_cod' => (int) ($settings->sent_unpaid_days_cod ?? UnpaidOrders::SENT_DAYS_COD),
            'sent_unpaid_days'     => (int) ($settings->sent_unpaid_days ?? UnpaidOrders::SENT_DAYS),
        ];
    }

    /**
     * @description The template fields of the settings (empty objects when not set yet) and
     *   `missing` (language → keys of the empty texts, active languages of the e-shop + Czech).
     * @param ShopSiteSetting|null $settings
     * @return array<string, object>
     */
    private function orderTemplate(?ShopSiteSetting $settings): array
    {
        $template = [];
        foreach (ShopOrderEmailTemplate::FIELDS as $field) {
            $template[$field] = (object) ($settings?->{$field} ?? []);
        }
        // texts missing per active language of the e-shop (Czech always) - shown in the editor
        $template['missing'] = (object) ShopOrderEmailTemplate::missingByLanguage($settings, TranslationController::activeLanguageCodes('shop'));

        return $template;
    }

    /**
     * @description Footer options of the public e-shop: whether the copyright line
     *   (`footer.copyright_text` of its texts) is shown. Read by the texts page of the admin.
     * @return JsonResponse { show_footer_copyright: bool }
     */
    public function showFooter(): JsonResponse
    {
        $settings = ShopSiteSetting::first();

        return $this->respond(['show_footer_copyright' => (bool) ($settings->show_footer_copyright ?? true)]);
    }

    /**
     * @description Shows or hides the copyright line of the public e-shop footer (all languages).
     *   No password: it changes a text on the pages, not their availability.
     * @param Request $request Body { show_footer_copyright: bool }.
     * @return JsonResponse { show_footer_copyright: bool }
     */
    public function updateFooter(Request $request): JsonResponse
    {
        $validated = $request->validate(['show_footer_copyright' => 'required|boolean']);

        $settings = ShopSiteSetting::first() ?? new ShopSiteSetting(['is_shop_active' => true, 'maintenance_message' => null]);
        $settings->show_footer_copyright = (bool) $validated['show_footer_copyright'];
        $settings->save();
        Cache::forget(self::CACHE_KEY);

        $state = $settings->show_footer_copyright ? 'shown' : 'hidden';
        $this->logAction($request, ShopLog::class, 'update', 'Shop', "Footer copyright line {$state}.", $settings->id, 'ShopSiteSetting');

        return $this->respond(['show_footer_copyright' => $settings->show_footer_copyright]);
    }
}
