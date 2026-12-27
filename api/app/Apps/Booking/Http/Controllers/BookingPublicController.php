<?php
/**
 * @file BookingPublicController.php
 * @path app/Apps/Booking/Http/Controllers/BookingPublicController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The public reservation pages (no sign-in, behind `booking.active`):
 *   - the list of the public events (active and paused, never archived or link-only);
 *   - one event by its reference - the slug of a public event, or the link token of any event
 *     (32 hex) - with what the form needs, whether it takes reservations now and the pause text;
 *   - the free times of up to `booking.availability_max_days` days;
 *   - a new reservation (route: per-IP limit, PublicFormGuard - honeypot, quota per recipient,
 *     captcha): the pause, the fields of the event, the acknowledgement of the privacy notice,
 *     then ReservationBooker (lock, limit per e-mail, check of the time); the confirmation e-mail
 *     with the calendar file and the cancel link; the e-mail to the administrators who switched
 *     it on (BookingRecipients - off by default);
 *   - the reservation of a cancel link and its cancelling (in its deadline).
 * @note Languages: every request may send `lang` (the language of the page - query, or the body of
 *   a reservation); only a language the visitors see is used, otherwise Czech (BookingLanguage::of).
 *   The texts of the events and of the pause are answered in it (a missing text = the Czech one;
 *   null pause text = the default text of the public pages); a new reservation remembers it - its
 *   e-mails, the calendar file and the cancel link (`/<language>/booking/cancel/…`) use it.
 * @security An archived event, a link-only event by its slug and an unknown reference are all the
 *   same 404. The answers never carry the internal ids, the e-mail or the contact of a reservation
 *   of the cancel link (only the event and the time). The log rows carry no contact of a visitor.
 * @dependencies BookingEvent, BookingReservation, BookingSetting, Availability, ReservationBooker,
 *   BookingConfirmationMail, BookingCancelledMail, BookingRecipients, LegalDocuments, PhoneNumber,
 *   LogsActivity.
 */

namespace App\Apps\Booking\Http\Controllers;

use App\Apps\Booking\Mail\BookingCancelledMail;
use App\Apps\Booking\Mail\BookingConfirmationMail;
use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Models\BookingSetting;
use App\Apps\Booking\Support\Availability;
use App\Apps\Booking\Support\BookingLanguage;
use App\Apps\Booking\Support\BookingRecipients;
use App\Apps\Booking\Support\ReservationBooker;
use App\Http\Controllers\Controller;
use App\Models\Core\CoreSecurityEvent;
use App\Rules\PhoneNumber;
use App\Support\Legal\LegalDocuments;
use App\Support\Seo\PublicUrl;
use App\Support\Time\AppTime;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

class BookingPublicController extends Controller
{
    use LogsActivity;

    /** @description Request fields never written into the log (contact of the visitor). */
    public const LOG_PRIVATE_KEYS = BookingReservation::AUDIT_MASKED;

    /** @description Text of a paused event when the administration wrote none. */
    public const DEFAULT_EVENT_PAUSE = 'This reservation does not take new reservations at the moment.';

    /** @description Longest note of a visitor. */
    public const NOTE_MAX = 2000;

    /**
     * @description The public events (active and paused), by name in the language.
     * @param Request $request lang
     * @return JsonResponse
     */
    public function events(Request $request): JsonResponse
    {
        $lang = BookingLanguage::of($request->query('lang'));
        $events = BookingEvent::query()
            ->where('visibility', BookingEvent::VISIBILITY_PUBLIC)
            ->whereIn('status', [BookingEvent::STATUS_ACTIVE, BookingEvent::STATUS_PAUSED])
            ->get();
        $settings = $this->settings();

        return $this->respond($events->map(fn (BookingEvent $event) => [
            'ref'         => $event->slug,
            'name'        => (string) $event->text('name', $lang),
            'description' => $event->text('description', $lang),
            'location'    => $event->text('location', $lang),
            'accepting'   => $this->accepting($event, $settings, $lang)['accepting'],
        ])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all());
    }

    /**
     * @description One event for its page, its texts in the language.
     * @param Request $request lang
     * @param string $ref Slug of a public event, or the link token.
     * @return JsonResponse 404 for an unknown / archived / link-only-by-slug event.
     */
    public function show(Request $request, string $ref): JsonResponse
    {
        $event = $this->resolve($ref);
        if ($event === null) {
            return $this->notFound();
        }
        $lang = BookingLanguage::of($request->query('lang'));
        $zone = AppTime::displayZone();
        $today = Carbon::now()->setTimezone($zone)->startOfDay();

        return $this->respond(array_merge([
            'ref'                 => $ref,
            // the public list knows a public event by its slug, the page opened by the link only by the token
            'public_ref'          => $event->visibility === BookingEvent::VISIBILITY_PUBLIC ? $event->slug : null,
            'name'                => (string) $event->text('name', $lang),
            'description'         => $event->text('description', $lang),
            'location'            => $event->text('location', $lang),
            'mode'                => $event->mode,
            'capacity_unit'       => $event->capacity_unit,
            'max_persons'         => $event->capacity_unit === BookingEvent::UNIT_PERSONS ? $this->maxPersons($event) : 1,
            'durations'           => $event->mode === BookingEvent::MODE_DURATION ? $event->durationOptions() : [],
            'fields'              => ['phone' => $event->field_phone, 'note' => $event->field_note],
            'note_health_warning' => $event->note_health_warning,
            'allow_client_cancel' => $event->allow_client_cancel,
            'first_day'           => $today->format('Y-m-d'),
            'last_day'            => $today->copy()->addDays($event->max_days_ahead)->format('Y-m-d'),
            'max_range_days'      => (int) config('booking.availability_max_days', 42),
            'zone'                => $zone,
        ], $this->accepting($event, $this->settings(), $lang)));
    }

    /**
     * @description Free times of the days from–to (at most `booking.availability_max_days`).
     * @param Request $request from, to ("Y-m-d"), duration (mode duration), persons.
     * @param string $ref
     * @return JsonResponse {accepting, days} - no days while the event does not take reservations.
     */
    public function availability(Request $request, string $ref): JsonResponse
    {
        $event = $this->resolve($ref);
        if ($event === null) {
            return $this->notFound();
        }
        $validated = $request->validate([
            'from'     => 'required|date_format:Y-m-d',
            'to'       => 'required|date_format:Y-m-d|after_or_equal:from',
            'duration' => $this->durationRules($event, false),
            'persons'  => ['sometimes', 'integer', 'min:1', 'max:' . $this->maxPersons($event)],
        ]);
        $span = Carbon::createFromFormat('!Y-m-d', $validated['from'])->diffInDays(Carbon::createFromFormat('!Y-m-d', $validated['to']));
        if ($span >= (int) config('booking.availability_max_days', 42)) {
            return response()->json(['message' => 'The range of days is too long.', 'errors' => ['to' => ['The range of days is too long.']]], 422);
        }

        $accepting = $this->accepting($event, $this->settings(), BookingLanguage::PRIMARY)['accepting'];
        $days = $accepting ? (new Availability($event))->days(
            $validated['from'], $validated['to'],
            isset($validated['duration']) ? (int) $validated['duration'] : null,
            (int) ($validated['persons'] ?? 1),
        ) : [];

        return $this->respond(['accepting' => $accepting, 'days' => $days]);
    }

    /**
     * @description A new reservation of the public form.
     * @param Request $request starts_at (ISO), duration?, persons?, name, email, phone?, note?, privacy_ack.
     * @param string $ref
     * @return JsonResponse 201 {event, starts_at, ends_at, persons, cancel_until}; 404; 409 PAUSED /
     *   SLOT_TAKEN; 422 fields / EMAIL_LIMIT / IP_LIMIT / SLOT_INVALID.
     */
    public function store(Request $request, string $ref): JsonResponse
    {
        $event = $this->resolve($ref);
        if ($event === null) {
            return $this->notFound();
        }
        $lang = BookingLanguage::of($request->input('lang'));
        $accepting = $this->accepting($event, $this->settings(), $lang);
        if (!$accepting['accepting']) {
            return response()->json([
                'message'       => $accepting['pause_message'] ?? ($accepting['paused'] === 'all' ? BookingMaintenanceController::DEFAULT_PAUSE_MESSAGE : self::DEFAULT_EVENT_PAUSE),
                'error_code'    => 'PAUSED',
                'pause_message' => $accepting['pause_message'],
            ], 409);
        }

        $validated = $request->validate(array_merge([
            'starts_at'   => ['required', 'string', 'regex:' . BookingReservation::ISO_TIME],
            'duration'    => $this->durationRules($event, true),
            'persons'     => $event->capacity_unit === BookingEvent::UNIT_PERSONS
                ? ['required', 'integer', 'min:1', 'max:' . $this->maxPersons($event)]
                : ['sometimes', 'integer', 'in:1'],
            'name'        => 'required|string|max:160',
            'email'       => 'required|email:rfc|max:190',
            'privacy_ack' => 'accepted',
        ], $this->contactRules($event)));

        $result = ReservationBooker::book($event, Carbon::parse($validated['starts_at'])->utc(),
            isset($validated['duration']) ? (int) $validated['duration'] : null, [
                'persons'                   => (int) ($validated['persons'] ?? 1),
                'name'                      => trim($validated['name']),
                'email'                     => mb_strtolower(trim($validated['email'])),
                'phone'                     => $event->field_phone === BookingEvent::FIELD_HIDDEN ? null : ($validated['phone'] ?? null),
                'note'                      => $event->field_note === BookingEvent::FIELD_HIDDEN ? null : ($validated['note'] ?? null),
                'source'                    => BookingReservation::SOURCE_PUBLIC,
                'lang'                      => $lang,
                'consent_at'                => Carbon::now(),
                // the proof of the consent: the version of the privacy policy the page showed
                'privacy_policy_version_id' => LegalDocuments::versionIdFor('gdpr', $lang),
            ], ipHash: $event->max_active_per_ip > 0 ? BookingReservation::ipHash((string) $request->ip()) : null);

        if ($result['error'] === ReservationBooker::EMAIL_LIMIT) {
            // one address holding the most times of an event - a sign of blocking the times (B9)
            CoreSecurityEvent::record('booking_email_limit', 'warning', $request->ip(), $this->securityContext($request, ['event_id' => $event->id]));

            return response()->json([
                'message'    => 'This e-mail address already has the most reservations allowed for this event.',
                'error_code' => ReservationBooker::EMAIL_LIMIT,
                'errors'     => ['email' => ['This e-mail address already has the most reservations allowed for this event.']],
            ], 422);
        }
        if ($result['error'] === ReservationBooker::IP_LIMIT) {
            // one connection holding the most times of an event (the optional limit per IP)
            CoreSecurityEvent::record('booking_ip_limit', 'warning', $request->ip(), $this->securityContext($request, ['event_id' => $event->id]));

            return response()->json([
                'message'    => 'The most reservations allowed for this event have already been made from your connection.',
                'error_code' => ReservationBooker::IP_LIMIT,
            ], 422);
        }
        if ($result['error'] !== null) {
            return $result['error'] === ReservationBooker::SLOT_TAKEN
                ? response()->json(['message' => 'This time has just been taken. Please choose another one.', 'error_code' => ReservationBooker::SLOT_TAKEN], 409)
                : response()->json(['message' => 'This time cannot be booked.', 'error_code' => ReservationBooker::SLOT_INVALID, 'errors' => ['starts_at' => ['This time cannot be booked.']]], 422);
        }

        /** @var BookingReservation $reservation */
        $reservation = $result['reservation'];
        $this->logAction($request, BookingLog::class, 'reservation_created', 'BookingReservation',
            "New reservation ID: {$reservation->id} of the event \"{$event->name}\" (public form).",
            $reservation->id, 'BookingReservation', self::LOG_PRIVATE_KEYS);

        $cancelUrl = $event->allow_client_cancel ? self::cancelUrl((string) $result['token'], $lang) : null;
        try {
            Mail::to($reservation->email)->queue(new BookingConfirmationMail($reservation, $cancelUrl));
        } catch (\Throwable $e) {
            report($e);
            // only the kind of the error - the text of a mail error often holds the address (B17)
            $this->logAction($request, BookingLog::class, 'error', 'BookingReservation',
                'Failed to send the confirmation e-mail (' . class_basename($e) . ').', $reservation->id, 'BookingReservation', self::LOG_PRIVATE_KEYS);
        }
        // the administrators who switched the e-mails of new reservations on (off by default)
        try {
            BookingRecipients::announce($reservation->setRelation('event', $event));
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['data' => [
            'event'        => (string) $event->text('name', $lang),
            'location'     => $event->text('location', $lang),
            'starts_at'    => AppTime::api($reservation->starts_at),
            'ends_at'      => AppTime::api($reservation->ends_at),
            'persons'      => $reservation->persons,
            'cancel_until' => $event->allow_client_cancel ? AppTime::api($this->cancelDeadline($event, $reservation)) : null,
        ]], 201);
    }

    /**
     * @description The reservation of a cancel link - only the event, the time and what may be done
     *   (the texts of the event in the language of the page).
     * @param Request $request lang
     * @param string $token
     * @return JsonResponse {event, location, starts_at, ends_at, persons, state, can_cancel,
     *   cancel_until, zone}; 404 for an unknown token.
     */
    public function cancelShow(Request $request, string $token): JsonResponse
    {
        $reservation = BookingReservation::findByCancelToken($token);
        if ($reservation === null || $reservation->event === null) {
            return $this->unknownToken($request);
        }

        return $this->respond($this->cancelPayload($reservation, BookingLanguage::of($request->query('lang'))));
    }

    /**
     * @description Cancels the reservation of a cancel link (in its deadline) and confirms it by
     *   e-mail.
     * @param Request $request
     * @param string $token
     * @return JsonResponse 200 with the state; 404; 409 CANCEL_CLOSED (cancelled, past, after the
     *   deadline or the event does not allow it).
     */
    public function cancel(Request $request, string $token): JsonResponse
    {
        $found = BookingReservation::findByCancelToken($token);
        if ($found === null || $found->event === null) {
            return $this->unknownToken($request);
        }
        // the row locked: two clicks at once cancel (and send the e-mail) once (B30)
        $lang = BookingLanguage::of($request->input('lang'));
        $reservation = DB::transaction(function () use ($found, $lang) {
            $reservation = BookingReservation::with('event')->lockForUpdate()->findOrFail($found->id);
            if (!$this->cancelPayload($reservation, $lang)['can_cancel']) {
                return null;
            }
            $reservation->forceFill([
                'status'       => BookingReservation::STATUS_CANCELLED_CLIENT,
                'cancelled_at' => Carbon::now(),
                'ip_hash'      => null, // only for the limit of the future reservations
            ])->save();

            return $reservation;
        });
        if ($reservation === null) {
            return response()->json(['message' => 'This reservation can no longer be cancelled here.', 'error_code' => 'CANCEL_CLOSED'], 409);
        }
        $this->logAction($request, BookingLog::class, 'reservation_cancelled', 'BookingReservation',
            "Reservation ID: {$reservation->id} of the event \"{$reservation->event->name}\" cancelled by the visitor (cancel link).",
            $reservation->id, 'BookingReservation', self::LOG_PRIVATE_KEYS);

        try {
            Mail::to($reservation->email)->queue(new BookingCancelledMail($reservation, false));
        } catch (\Throwable $e) {
            report($e);
        }

        return $this->respond($this->cancelPayload($reservation->fresh(['event']), $lang));
    }

    /**
     * @description The event of a reference: a link token (32 hex) reaches any event that is not
     *   archived, a slug only a public one.
     * @param string $ref
     * @return BookingEvent|null
     */
    private function resolve(string $ref): ?BookingEvent
    {
        $query = BookingEvent::query()->where('status', '!=', BookingEvent::STATUS_ARCHIVED);
        if (preg_match(BookingEvent::TOKEN_PATTERN, $ref)) {
            return $query->where('link_token', $ref)->first();
        }
        if (!preg_match(BookingEvent::SLUG_PATTERN, $ref) || strlen($ref) > 80) {
            return null;
        }

        return $query->where('slug', $ref)->where('visibility', BookingEvent::VISIBILITY_PUBLIC)->first();
    }

    /**
     * @description Whether the event takes reservations now (the global pause first, then the
     *   pause of the event) and the text shown when it does not.
     * @param BookingEvent $event
     * @param BookingSetting $settings
     * @param string $lang Language of the text.
     * @return array{accepting: bool, paused: string|null, pause_message: string|null} `paused`: 'all'
     *   (the global pause) / 'event'; `pause_message` in the language (otherwise Czech), null = no
     *   own text (the public pages show their default text of the language).
     */
    private function accepting(BookingEvent $event, BookingSetting $settings, string $lang): array
    {
        if (!$settings->is_accepting) {
            return ['accepting' => false, 'paused' => 'all', 'pause_message' => $settings->pauseText($lang)];
        }
        if ($event->status !== BookingEvent::STATUS_ACTIVE) {
            return ['accepting' => false, 'paused' => 'event', 'pause_message' => $event->text('pause_message', $lang)];
        }

        return ['accepting' => true, 'paused' => null, 'pause_message' => null];
    }

    /**
     * @description The settings row (cached like the maintenance middleware).
     * @return BookingSetting
     */
    private function settings(): BookingSetting
    {
        return Cache::remember(BookingSetting::ACTIVE_CACHE_KEY, 300, fn () => BookingSetting::current());
    }

    /**
     * @description Most persons of one reservation (the setting of the event within the limit).
     * @param BookingEvent $event
     * @return int
     */
    private function maxPersons(BookingEvent $event): int
    {
        if ($event->capacity_unit !== BookingEvent::UNIT_PERSONS) {
            return 1;
        }

        return max(1, min((int) ($event->max_persons ?: $event->capacity), (int) config('booking.max_persons', 100)));
    }

    /**
     * @description Rules of the length of stay: one of the offered lengths in the mode duration,
     *   nothing in the mode slots.
     * @param BookingEvent $event
     * @param bool $required Whether it must be sent (a reservation).
     * @return array<int, mixed>
     */
    private function durationRules(BookingEvent $event, bool $required): array
    {
        if ($event->mode !== BookingEvent::MODE_DURATION) {
            return ['prohibited'];
        }

        return [$required ? 'required' : 'sometimes', 'integer', Rule::in($event->durationOptions())];
    }

    /**
     * @description Rules of the phone and the note by the fields of the event (a hidden field is
     *   ignored).
     * @param BookingEvent $event
     * @return array<string, array<int, mixed>>
     */
    private function contactRules(BookingEvent $event): array
    {
        $presence = fn (string $state) => $state === BookingEvent::FIELD_REQUIRED ? 'required' : 'nullable';

        return [
            'phone' => [$presence($event->field_phone), 'string', 'max:40', new PhoneNumber()],
            'note'  => [$presence($event->field_note), 'string', 'max:' . self::NOTE_MAX],
        ];
    }

    /**
     * @description The last moment the visitor may cancel.
     * @param BookingEvent $event
     * @param BookingReservation $reservation
     * @return Carbon
     */
    private function cancelDeadline(BookingEvent $event, BookingReservation $reservation): Carbon
    {
        return $reservation->starts_at->copy()->subMinutes(max(0, $event->cancel_notice_minutes));
    }

    /**
     * @description What the cancel page shows: the event and the time, the state
     *   (confirmed / cancelled / past) and whether it may be cancelled now.
     * @param BookingReservation $reservation
     * @param string $lang Language of the page (the texts of the event).
     * @return array<string, mixed>
     */
    private function cancelPayload(BookingReservation $reservation, string $lang): array
    {
        $event = $reservation->event;
        $deadline = $this->cancelDeadline($event, $reservation);
        $state = $reservation->isCancelled() ? 'cancelled'
            : ($reservation->status !== BookingReservation::STATUS_CONFIRMED || $reservation->starts_at->lte(Carbon::now()) ? 'past' : 'confirmed');

        return [
            'event'        => (string) $event->text('name', $lang),
            'location'     => $event->text('location', $lang),
            'starts_at'    => AppTime::api($reservation->starts_at),
            'ends_at'      => AppTime::api($reservation->ends_at),
            'persons'      => $reservation->persons,
            'state'        => $state,
            'can_cancel'   => $state === 'confirmed' && $event->allow_client_cancel && Carbon::now()->lt($deadline),
            'cancel_until' => $event->allow_client_cancel ? AppTime::api($deadline) : null,
            // the times are shown in the zone of the reservations (like the event page)
            'zone'         => AppTime::displayZone(),
        ];
    }

    /**
     * @description The address of the cancel page of a token in the language of the reservation
     *   (`https://…/en/booking/cancel/<token>`).
     * @param string $token
     * @param string $lang Language of the reservation.
     * @return string
     */
    public static function cancelUrl(string $token, string $lang): string
    {
        return PublicUrl::to('/booking/cancel/' . $token, $lang);
    }

    /**
     * @description The one 404 of an unknown reference / token.
     * @return JsonResponse
     */
    /**
     * @description An unknown cancel link: 404 and a security event (someone trying links - the
     *   tokens cannot be guessed, many tries from one address are worth a look).
     * @param Request $request
     * @return JsonResponse
     */
    private function unknownToken(Request $request): JsonResponse
    {
        CoreSecurityEvent::record('booking_cancel_token_invalid', 'warning', $request->ip(), $this->securityContext($request));

        return $this->notFound();
    }

    /**
     * @description Context of a security event with the route TEMPLATE instead of the path - the
     *   path holds a token (cancel link, secret link of an event): it is never stored, and the
     *   tries of one IP aggregate into one row instead of a row per token.
     * @param Request $request
     * @param array<string, mixed> $extra Extra keys.
     * @return array<string, mixed>
     */
    private function securityContext(Request $request, array $extra = []): array
    {
        return CoreSecurityEvent::contextFromRequest($request, ['route' => $request->route()?->uri() ?? 'booking/public', ...$extra]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }
}
