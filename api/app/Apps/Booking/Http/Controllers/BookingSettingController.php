<?php
/**
 * @file BookingSettingController.php
 * @path app/Apps/Booking/Http/Controllers/BookingSettingController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Settings of the reservations (booking/settings):
 *   - the global pause - the public pages stay up, no event takes reservations and the visitor
 *     reads the pause message in his language (`pause_message_i18n`, an empty text = the default
 *     text of the public pages). The existing reservations stay valid (also their cancel links);
 *   - the texts of the e-mails to the visitors per language (booking/settings/email-template -
 *     BookingEmailTemplate, the shape of the shared e-mail editor of the admin): saved only with
 *     every Czech text filled in (Czech = the default language);
 *   - the copyright line of the footer of the public pages shown (booking/settings/footer - the
 *     switch of the page Texty rezervací, like the texts of the website and the e-shop).
 * @dependencies BookingSetting, BookingEmailTemplate, BookingLanguage, I18nText, LogsActivity, BookingLog.
 */

namespace App\Apps\Booking\Http\Controllers;

use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingSetting;
use App\Apps\Booking\Support\BookingEmailTemplate;
use App\Apps\Booking\Support\BookingLanguage;
use App\Http\Controllers\Api\TranslationController;
use App\Http\Controllers\Controller;
use App\Support\I18n\I18nText;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class BookingSettingController extends Controller
{
    use LogsActivity;

    /** @description Longest pause message of one language. */
    public const PAUSE_MAX = 500;

    /**
     * @description The pause and its message per language.
     * @return JsonResponse
     */
    public function show(): JsonResponse
    {
        return $this->respond($this->payload(BookingSetting::current()));
    }

    /**
     * @description Saves the pause and / or its message per language (only the languages of the
     *   reservations are kept); switching the pause is logged.
     * @param Request $request is_accepting?, pause_message_i18n? ({ lang: text })
     * @return JsonResponse
     */
    public function update(Request $request): JsonResponse
    {
        $request->validate([
            'is_accepting'         => 'sometimes|boolean',
            'pause_message_i18n'   => 'sometimes|nullable|array|max:' . I18nText::MAX_LANGUAGES,
            'pause_message_i18n.*' => 'nullable|string|max:' . self::PAUSE_MAX,
        ]);

        $settings = BookingSetting::current();
        $wasAccepting = (bool) $settings->is_accepting;
        if ($request->has('is_accepting')) {
            $settings->is_accepting = $request->boolean('is_accepting');
        }
        if ($request->has('pause_message_i18n')) {
            $texts = I18nText::clean($request->input('pause_message_i18n'), self::PAUSE_MAX, true, BookingLanguage::codes());
            $settings->pause_message_i18n = $texts === [] ? null : $texts;
        }
        $settings->save();
        Cache::forget(BookingSetting::ACTIVE_CACHE_KEY);

        if ($wasAccepting !== (bool) $settings->is_accepting) {
            $user = $request->user();
            $this->logAction($request, BookingLog::class, $settings->is_accepting ? 'reservations_resumed' : 'reservations_paused', 'BookingSetting',
                $settings->is_accepting
                    ? "User {$user->user_email} resumed taking reservations."
                    : "User {$user->user_email} paused all reservations.",
                $settings->id, 'BookingSetting');
        }

        return $this->respond($this->payload($settings));
    }

    /**
     * @description The texts of the e-mails per language (the shared e-mail editor).
     * @return JsonResponse { booking_email_*_i18n, missing }
     */
    public function showEmailTemplate(): JsonResponse
    {
        return $this->respond($this->template(BookingSetting::current()));
    }

    /**
     * @description Saves the texts of the e-mails (all languages at once). Only the languages of
     *   the reservations and the known texts are kept; plain text (tags removed, line breaks kept
     *   in intro / outro / the long texts of the cancellation); an empty text is dropped (the
     *   e-mail then uses the Czech one). Refused (422, `errors.missing`) while a Czech text is
     *   empty. A change is logged.
     * @param Request $request { booking_email_*_i18n }
     * @return JsonResponse { data: { booking_email_*_i18n, missing } }
     */
    public function updateEmailTemplate(Request $request): JsonResponse
    {
        $request->validate(array_merge(
            array_fill_keys(BookingEmailTemplate::FIELDS, 'sometimes|nullable|array|max:' . I18nText::MAX_LANGUAGES),
            ['booking_email_labels_i18n.*' => 'nullable|array|max:' . count(BookingEmailTemplate::DEFAULTS)],
        ));
        $languages = BookingLanguage::codes();
        $settings = BookingSetting::current();

        foreach (BookingEmailTemplate::FLAT as $field) {
            $key = BookingEmailTemplate::PREFIX . "_{$field}_i18n";
            if ($request->has($key)) {
                $long = in_array($field, ['intro', 'outro'], true);
                $settings->{$key} = I18nText::clean($request->input($key), $long ? BookingEmailTemplate::LONG_LIMIT : BookingEmailTemplate::SHORT_LIMIT, $long, $languages);
            }
        }
        if ($request->has('booking_email_labels_i18n')) {
            $labels = [];
            foreach ((array) $request->input('booking_email_labels_i18n', []) as $lang => $texts) {
                if (!is_string($lang) || !in_array(strtolower($lang), $languages, true) || !is_array($texts)) {
                    continue;
                }
                foreach (array_keys(BookingEmailTemplate::DEFAULTS) as $label) {
                    if (in_array($label, BookingEmailTemplate::FLAT, true)) {
                        continue;
                    }
                    $long = in_array($label, BookingEmailTemplate::LONG_LABELS, true);
                    $clean = I18nText::clean([$lang => $texts[$label] ?? null], $long ? BookingEmailTemplate::LONG_LIMIT : BookingEmailTemplate::SHORT_LIMIT, $long);
                    if (($clean[strtolower($lang)] ?? '') !== '') {
                        $labels[strtolower($lang)][$label] = $clean[strtolower($lang)];
                    }
                }
            }
            $settings->booking_email_labels_i18n = $labels;
        }
        if (($missing = BookingEmailTemplate::missingDefaults($settings)) !== []) {
            return response()->json(['message' => BookingEmailTemplate::MISSING_MESSAGE, 'errors' => ['missing' => $missing]], 422);
        }
        if ($settings->isDirty(BookingEmailTemplate::FIELDS)) {
            $settings->save();
            $this->logAction($request, BookingLog::class, 'mail_texts_updated', 'BookingSetting',
                'Changed the texts of the e-mails to the visitors.', $settings->id, 'BookingSetting');
        }

        return $this->respond($this->template($settings));
    }

    /**
     * @description Footer options of the public reservation pages: whether the copyright line
     *   (`footer.copyright_text` of their texts) is shown. Read by the page Texty rezervací.
     * @return JsonResponse { show_footer_copyright: bool }
     */
    public function showFooter(): JsonResponse
    {
        return $this->respond(['show_footer_copyright' => (bool) BookingSetting::stored()->show_footer_copyright]);
    }

    /**
     * @description Shows or hides the copyright line of the public footer (all languages); logged
     *   when it changed.
     * @param Request $request Body { show_footer_copyright: bool }.
     * @return JsonResponse { show_footer_copyright: bool }
     */
    public function updateFooter(Request $request): JsonResponse
    {
        $validated = $request->validate(['show_footer_copyright' => 'required|boolean']);
        $settings = BookingSetting::current();
        $settings->show_footer_copyright = (bool) $validated['show_footer_copyright'];
        if ($settings->isDirty('show_footer_copyright')) {
            $settings->save();
            Cache::forget(BookingSetting::ACTIVE_CACHE_KEY);
            $state = $settings->show_footer_copyright ? 'shown' : 'hidden';
            $this->logAction($request, BookingLog::class, 'footer_updated', 'BookingSetting', "Footer copyright line {$state}.", $settings->id, 'BookingSetting');
        }

        return $this->respond(['show_footer_copyright' => (bool) $settings->show_footer_copyright]);
    }

    /**
     * @description The answer of the pause.
     * @param BookingSetting $settings
     * @return array<string, mixed>
     */
    private function payload(BookingSetting $settings): array
    {
        return [
            'is_accepting'       => (bool) $settings->is_accepting,
            'pause_message_i18n' => (object) ($settings->pause_message_i18n ?? []),
        ];
    }

    /**
     * @description The template columns (empty objects when not set yet) and `missing` (language →
     *   keys of the empty texts, Czech and the active languages of the reservations).
     * @param BookingSetting $settings
     * @return array<string, object>
     */
    private function template(BookingSetting $settings): array
    {
        $template = [];
        foreach (BookingEmailTemplate::FIELDS as $field) {
            $template[$field] = (object) ($settings->{$field} ?? []);
        }
        $template['missing'] = (object) BookingEmailTemplate::missingByLanguage($settings, TranslationController::activeLanguageCodes(BookingLanguage::MODULE));

        return $template;
    }
}
