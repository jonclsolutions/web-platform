<?php
/**
 * @file BookingReservationController.php
 * @path app/Apps/Booking/Http/Controllers/BookingReservationController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reservations of the administration (booking/reservations):
 *   - the list: search (name, e-mail, phone), event, state, source, day of the start, quick
 *     choices (upcoming / today / unresolved / cancelled), the filter builder, sorting, pages or all rows
 *     (export); an upcoming reservation whose time the event no longer offers is marked
 *     `outside_schedule`;
 *   - one reservation;
 *   - a new reservation for somebody (ReservationBooker: the window ignored, no limit per e-mail;
 *     a full time is refused with 409 SLOT_TAKEN and its free places until the admin confirms it
 *     with `over_capacity`), the confirmation e-mail only when asked (off by default);
 *   - corrections: the contact, the internal note, the attendance (attended / no-show / back to
 *     confirmed) - never of a cancelled one;
 *   - cancel one or many (an optional reason; the e-mail to the visitor only when asked, off by
 *     default).
 * @note The log rows name the reservations by their id and the event, never by the contact.
 * @dependencies BookingReservation, BookingEvent, ReservationBooker, Availability,
 *   BookingReservationResource, BookingConfirmationMail, BookingCancelledMail, ListFilter,
 *   AppliesSafeSorting, LogsActivity, BookingLog, AppTime.
 */

namespace App\Apps\Booking\Http\Controllers;

use App\Apps\Booking\Http\Resources\BookingReservationResource;
use App\Apps\Booking\Mail\BookingCancelledMail;
use App\Apps\Booking\Mail\BookingConfirmationMail;
use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Support\Availability;
use App\Apps\Booking\Support\EventTimes;
use App\Apps\Booking\Support\BookingLanguage;
use App\Apps\Booking\Support\ReservationBooker;
use App\Http\Controllers\Controller;
use App\Rules\PhoneNumber;
use App\Support\Audit\Authorship;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Time\AppTime;
use App\Traits\AppliesSafeSorting;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

class BookingReservationController extends Controller
{
    use AppliesSafeSorting, LogsActivity;

    /** @description Default and largest page of the list. */
    private const PER_PAGE = 15;
    private const MAX_PER_PAGE = 100;

    /** @description Request fields never written into the log (contact of the visitor). */
    private const LOG_PRIVATE_KEYS = [...BookingReservation::AUDIT_MASKED, 'reason'];

    /** @description Attendance states that need the reservation to have begun. */
    private const AFTER_START = [BookingReservation::STATUS_ATTENDED, BookingReservation::STATUS_NO_SHOW];

    /** @description States the administration may set by hand (attendance). */
    private const ATTENDANCE = [BookingReservation::STATUS_CONFIRMED, BookingReservation::STATUS_ATTENDED, BookingReservation::STATUS_NO_SHOW];

    /**
     * @description Fields of the filter builder of the list.
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id'         => ListField::number('id'),
            'event_id'   => ListField::number('event_id'),
            'name'       => ListField::text('name'),
            'email'      => ListField::text('email'),
            'phone'      => ListField::text('phone'),
            'persons'    => ListField::number('persons'),
            'status'     => ListField::choice('status', BookingReservation::STATUSES),
            'source'     => ListField::choice('source', [BookingReservation::SOURCE_PUBLIC, BookingReservation::SOURCE_ADMIN]),
            'starts_at'  => ListField::date('starts_at'),
            'created_at' => ListField::date('created_at'),
        ];
    }

    /**
     * @description The reservations.
     * @param Request $request search, event_id, status, source, day, preset (upcoming / today /
     *   unresolved - confirmed, ended, waiting for the result / cancelled), filter conditions, sort_by / sort_direction, page / per_page, no_pagination.
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = BookingReservation::query()->with('event:id,name,capacity_unit');

        if ($request->filled('search')) {
            $text = (string) $request->input('search');
            $query->where(function (Builder $group) use ($text) {
                foreach (['name', 'email', 'phone'] as $column) {
                    Like::contains($group, $column, $text, 'or');
                }
            });
        }
        foreach (['event_id', 'status', 'source'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, (string) $request->input($field));
            }
        }
        if ($request->filled('day')) {
            AppTime::whereDay($query, 'starts_at', (string) $request->input('day'), '=', 'day');
        }
        match ((string) $request->input('preset')) {
            'upcoming'   => $query->where('status', BookingReservation::STATUS_CONFIRMED)->where('starts_at', '>', Carbon::now()),
            'today'      => AppTime::whereDay($query->takingPlace(), 'starts_at', AppTime::today(AppTime::zone($request))),
            'unresolved' => $query->unresolved(),
            'cancelled'  => $query->whereIn('status', BookingReservation::CANCELLED),
            default      => null,
        };
        ListFilter::apply($query, $request, $this->filterFields());
        $this->applySorting($query, $request, 'starts_at', 'desc');

        if (filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN)) {
            $rows = $query->limit(5000)->get();
            $this->markOutsideSchedule($rows);

            return $this->respond(BookingReservationResource::collection($rows));
        }
        $page = $query->paginate(max(1, min(self::MAX_PER_PAGE, (int) $request->input('per_page', self::PER_PAGE))));
        $this->markOutsideSchedule($page->getCollection());

        return $this->respondPaginated($page, BookingReservationResource::class);
    }

    /**
     * @description One reservation.
     * @param int $id
     * @return JsonResponse
     */
    public function show(int $id): JsonResponse
    {
        $reservation = BookingReservation::with('event')->findOrFail($id);
        $this->markOutsideSchedule(collect([$reservation]));

        return $this->respond(new BookingReservationResource($reservation));
    }

    /**
     * @description A new reservation for somebody.
     * @param Request $request event_id, starts_at, duration?, persons?, name, email, phone?, note?,
     *   admin_note?, over_capacity?, send_email? (default false), lang? (language of the visitor -
     *   his e-mails and cancel link; Czech by default).
     * @return JsonResponse 201; 409 SLOT_TAKEN {available}; 422 SLOT_INVALID / fields;
     *   422 BOOKING_EVENT_ARCHIVED.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'event_id'      => 'required|integer|exists:booking_events,id',
            'starts_at'     => ['required', 'string', 'regex:' . BookingReservation::ISO_TIME],
            'duration'      => 'sometimes|nullable|integer|min:1',
            'persons'       => 'sometimes|integer|min:1|max:' . (int) config('booking.max_persons', 100),
            'name'          => 'required|string|max:160',
            'email'         => 'required|email:rfc|max:190',
            'phone'         => ['nullable', 'string', 'max:40', new PhoneNumber()],
            'note'          => 'nullable|string|max:' . BookingPublicController::NOTE_MAX,
            'admin_note'    => 'nullable|string|max:5000',
            'over_capacity' => 'sometimes|boolean',
            'send_email'    => 'sometimes|boolean',
            // language of the visitor: his e-mails and links (any language of the reservations)
            'lang'          => 'sometimes|nullable|string|max:8',
        ]);
        $event = BookingEvent::findOrFail((int) $validated['event_id']);
        $lang = BookingLanguage::forAdmin($validated['lang'] ?? null);
        if ($event->status === BookingEvent::STATUS_ARCHIVED) {
            return response()->json(['message' => 'An archived event takes no reservations.', 'error_code' => 'BOOKING_EVENT_ARCHIVED',
                'errors' => ['event_id' => ['An archived event takes no reservations.']]], 422);
        }

        $result = ReservationBooker::book($event, Carbon::parse($validated['starts_at'])->utc(),
            isset($validated['duration']) ? (int) $validated['duration'] : null, [
                'persons'    => (int) ($validated['persons'] ?? 1),
                'name'       => trim($validated['name']),
                'email'      => mb_strtolower(trim($validated['email'])),
                'phone'      => $validated['phone'] ?? null,
                'note'       => $validated['note'] ?? null,
                'admin_note' => $validated['admin_note'] ?? null,
                'source'     => BookingReservation::SOURCE_ADMIN,
                'lang'       => $lang,
            ], true, (bool) ($validated['over_capacity'] ?? false));

        if ($result['error'] === ReservationBooker::SLOT_TAKEN) {
            return response()->json([
                'message' => 'The time is full. Confirm to book it over the capacity.', 'error_code' => ReservationBooker::SLOT_TAKEN,
                'available' => $result['available'],
            ], 409);
        }
        if ($result['error'] !== null) {
            return response()->json(['message' => 'This time is not offered by the event.', 'error_code' => ReservationBooker::SLOT_INVALID,
                'errors' => ['starts_at' => ['This time is not offered by the event.']]], 422);
        }

        /** @var BookingReservation $reservation */
        $reservation = $result['reservation'];
        $over = $result['available'] < $event->unitsOf($reservation->persons) ? ' over the capacity' : '';
        $this->logAction($request, BookingLog::class, 'reservation_created', 'BookingReservation',
            "Created reservation ID: {$reservation->id} of the event \"{$event->name}\" in the administration{$over}.",
            $reservation->id, 'BookingReservation', self::LOG_PRIVATE_KEYS);

        if ((bool) ($validated['send_email'] ?? false)) {
            $cancelUrl = $event->allow_client_cancel ? BookingPublicController::cancelUrl((string) $result['token'], $lang) : null;
            $this->mail($request, $reservation, new BookingConfirmationMail($reservation, $cancelUrl));
        }

        return $this->respond(new BookingReservationResource($reservation->fresh('event')), 201);
    }

    /**
     * @description Corrects the contact, the internal note or the attendance of a reservation that
     *   is not cancelled.
     * @param Request $request name?, email?, phone?, note?, admin_note?, status? (confirmed /
     *   attended / no_show).
     * @param int $id
     * @return JsonResponse 200; 409 BOOKING_CANCELLED; 409 BOOKING_ANONYMIZED (the retention erased
     *   its personal data - nothing to correct); 422 BOOKING_NOT_STARTED (attendance of a
     *   reservation that has not begun).
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $reservation = BookingReservation::with('event')->findOrFail($id);
        $validated = $request->validate([
            'name'       => 'sometimes|required|string|max:160',
            'email'      => 'sometimes|required|email:rfc|max:190',
            'phone'      => ['sometimes', 'nullable', 'string', 'max:40', new PhoneNumber()],
            'note'       => 'sometimes|nullable|string|max:' . BookingPublicController::NOTE_MAX,
            'admin_note' => 'sometimes|nullable|string|max:5000',
            'status'     => ['sometimes', Rule::in(self::ATTENDANCE)],
        ]);
        if ($reservation->isCancelled()) {
            return response()->json(['message' => 'A cancelled reservation cannot be changed.', 'error_code' => 'BOOKING_CANCELLED'], 409);
        }
        if ($reservation->isAnonymized()) {
            return response()->json(['message' => 'An anonymised reservation cannot be changed.', 'error_code' => 'BOOKING_ANONYMIZED'], 409);
        }
        if (in_array($validated['status'] ?? null, self::AFTER_START, true) && $reservation->starts_at->isFuture()) {
            return response()->json(['message' => 'The attendance can be recorded once the reservation has begun.', 'error_code' => 'BOOKING_NOT_STARTED',
                'errors' => ['status' => ['The attendance can be recorded once the reservation has begun.']]], 422);
        }
        if (isset($validated['email'])) {
            $validated['email'] = mb_strtolower(trim($validated['email']));
        }
        $reservation->fill($validated)->save();

        $changed = array_keys(array_diff_key($reservation->getChanges(), array_flip(['updated_at', ...Authorship::COLUMNS])));
        if ($changed !== []) {
            $this->logAction($request, BookingLog::class, 'reservation_updated', 'BookingReservation',
                "Updated reservation ID: {$reservation->id} of the event \"{$reservation->event->name}\": " . implode(', ', $changed) . '.',
                $reservation->id, 'BookingReservation', self::LOG_PRIVATE_KEYS);
        }

        return $this->show($reservation->id);
    }

    /**
     * @description Cancels one reservation - only a confirmed one that has not begun (a visit that
     *   took place is never cancelled afterwards); the row is locked, so two cancellations at once
     *   send one e-mail.
     * @param Request $request reason?, send_email? (default false).
     * @param int $id
     * @return JsonResponse 200; 409 BOOKING_CANCELLED (already cancelled); 409
     *   BOOKING_NOT_CANCELLABLE (attended, no-show or begun).
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['reason' => 'nullable|string|max:500', 'send_email' => 'sometimes|boolean']);
        BookingReservation::query()->findOrFail($id);
        $refusal = DB::transaction(function () use ($id, $validated) {
            $reservation = BookingReservation::with('event')->lockForUpdate()->findOrFail($id);
            if ($reservation->isCancelled()) {
                return ['message' => 'The reservation is already cancelled.', 'error_code' => 'BOOKING_CANCELLED'];
            }
            if (!$reservation->isCancellable()) {
                return ['message' => 'Only an upcoming confirmed reservation can be cancelled.', 'error_code' => 'BOOKING_NOT_CANCELLABLE'];
            }
            $this->markCancelled($reservation, $validated['reason'] ?? null);

            return null;
        });
        if ($refusal !== null) {
            return response()->json($refusal, 409);
        }
        $reservation = BookingReservation::with('event')->findOrFail($id);
        if ((bool) ($validated['send_email'] ?? false)) {
            $this->mail($request, $reservation, new BookingCancelledMail($reservation, true));
        }
        $this->logAction($request, BookingLog::class, 'reservation_cancelled', 'BookingReservation',
            "Cancelled reservation ID: {$reservation->id} of the event \"{$reservation->event->name}\" in the administration.",
            $reservation->id, 'BookingReservation', self::LOG_PRIVATE_KEYS);

        return $this->show($reservation->id);
    }

    /**
     * @description Cancels many reservations at once - only the upcoming confirmed ones (the
     *   cancelled, attended and begun ones are skipped); optionally closes the day of an event
     *   too (an exception "closed" - the dialog "Cancel a day", so the freed times are not booked
     *   again).
     * @param Request $request ids[] (may be missing / empty only with close_event_id), reason?,
     *   send_email? (default false), close_event_id? + close_date? (Y-m-d) - both or none.
     * @return JsonResponse {cancelled: number, skipped: number, day_closed: bool}
     */
    public function bulkCancel(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // no ids only when the day is closed (a day without reservations)
            'ids'            => 'required_without:close_event_id|array|max:' . (int) config('booking.bulk_max', 500),
            'ids.*'          => 'integer',
            'reason'         => 'nullable|string|max:500',
            'send_email'     => 'sometimes|boolean',
            'close_event_id' => 'nullable|integer|exists:booking_events,id|required_with:close_date',
            'close_date'     => 'nullable|date_format:Y-m-d|required_with:close_event_id',
        ]);
        $ids = array_values(array_unique(array_map('intval', $validated['ids'] ?? [])));
        $cancelled = DB::transaction(function () use ($ids, $validated) {
            $rows = BookingReservation::with('event')->whereIn('id', $ids)->lockForUpdate()->get()
                ->filter(fn (BookingReservation $r) => $r->isCancellable())->values();
            foreach ($rows as $reservation) {
                $this->markCancelled($reservation, $validated['reason'] ?? null);
            }

            return $rows;
        });
        if ((bool) ($validated['send_email'] ?? false)) {
            foreach ($cancelled as $reservation) {
                $this->mail($request, $reservation, new BookingCancelledMail($reservation, true));
            }
        }
        if ($cancelled->isNotEmpty()) {
            $this->logAction($request, BookingLog::class, 'reservations_bulk_cancelled', 'BookingReservation',
                'Cancelled ' . $cancelled->count() . ' reservation(s) at once in the administration: IDs ' . $cancelled->pluck('id')->implode(', ') . '.',
                null, 'BookingReservation', self::LOG_PRIVATE_KEYS);
        }

        $dayClosed = false;
        if (!empty($validated['close_event_id']) && !empty($validated['close_date'])) {
            $event = BookingEvent::findOrFail((int) $validated['close_event_id']);
            $dayClosed = EventTimes::closeDay($event, (string) $validated['close_date'], $validated['reason'] ?? null);
            if ($dayClosed) {
                $this->logAction($request, BookingLog::class, 'event_updated', 'BookingEvent',
                    "Closed the day {$validated['close_date']} of the reservation event \"{$event->name}\" (ID: {$event->id}) when cancelling the day.",
                    $event->id, 'BookingEvent', self::LOG_PRIVATE_KEYS);
            }
        }

        return $this->respond(['cancelled' => $cancelled->count(), 'skipped' => count($ids) - $cancelled->count(), 'day_closed' => $dayClosed]);
    }

    /**
     * @description Marks a reservation cancelled by the administration (inside the transaction of
     *   the caller, the row locked).
     * @param BookingReservation $reservation
     * @param string|null $reason Reason for the visitor.
     * @return void
     */
    private function markCancelled(BookingReservation $reservation, ?string $reason): void
    {
        $reservation->forceFill([
            'status'        => BookingReservation::STATUS_CANCELLED_ADMIN,
            'cancelled_at'  => Carbon::now(),
            'cancel_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            'ip_hash'       => null, // only for the limit of the future reservations
        ])->save();
    }

    /**
     * @description Queues an e-mail to the visitor; a failure is reported and logged, never thrown.
     * @param Request $request
     * @param BookingReservation $reservation
     * @param \Illuminate\Mail\Mailable $mail
     * @return void
     */
    private function mail(Request $request, BookingReservation $reservation, \Illuminate\Mail\Mailable $mail): void
    {
        try {
            Mail::to($reservation->email)->queue($mail);
        } catch (\Throwable $e) {
            report($e);
            // only the kind of the error - the text of a mail error often holds the address (B17)
            $this->logAction($request, BookingLog::class, 'error', 'BookingReservation',
                'Failed to send an e-mail of the reservation (' . class_basename($e) . ').', $reservation->id, 'BookingReservation', self::LOG_PRIVATE_KEYS);
        }
    }

    /**
     * @description Marks the upcoming confirmed reservations whose time their event no longer
     *   offers (the rules changed after they were made).
     * @param Collection<int, BookingReservation> $rows
     * @return void
     */
    private function markOutsideSchedule(Collection $rows): void
    {
        $now = Carbon::now();
        $availabilities = [];
        foreach ($rows as $reservation) {
            if ($reservation->status !== BookingReservation::STATUS_CONFIRMED || $reservation->starts_at->lte($now)) {
                continue;
            }
            $availabilities[$reservation->event_id] ??= new Availability(BookingEvent::with(['rules', 'exceptions'])->find($reservation->event_id));
            $reservation->setAttribute('outside_schedule', !$availabilities[$reservation->event_id]->offers($reservation->starts_at, $reservation->ends_at));
        }
    }
}
