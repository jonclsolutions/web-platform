<?php
/**
 * @file BookingEventController.php
 * @path app/Apps/Booking/Http/Controllers/BookingEventController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reservation events of the administration (booking/events):
 *   - the list (search, state, visibility, sorting, the number of upcoming reservations; all of
 *     them at once for the choices of the other pages - `no_pagination`);
 *   - the detail with the weekly rules and the exceptions;
 *   - create (the name is enough - a free slug is made of it) and save as one whole (the rules and
 *     the exceptions sent replace the stored ones), both in one transaction;
 *   - a new link token (the old link stops working);
 *   - delete - refused while the event has an upcoming reservation (cancel them or archive it);
 *     the past reservations go with it; also several at once (bulk-delete - the events with an
 *     upcoming reservation are skipped and counted);
 *   - the times of a day range for the dialog of a new reservation of the administration (the
 *     window ignored, full times included).
 * @note Every change is one log row of the reservations with what changed (no contact of a
 *   visitor). Existing reservations are never changed by new rules (they may become "outside the
 *   schedule").
 * @dependencies BookingEvent, BookingReservation, SaveBookingEventRequest, BookingEventResource,
 *   Availability, ListQuery-like filters (ListFilter), LogsActivity, BookingLog.
 */

namespace App\Apps\Booking\Http\Controllers;

use App\Apps\Booking\Http\Requests\SaveBookingEventRequest;
use App\Apps\Booking\Http\Resources\BookingEventResource;
use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Support\Availability;
use App\Apps\Booking\Support\BookingLanguage;
use App\Apps\Booking\Support\EventTimes;
use App\Http\Controllers\Controller;
use App\Support\Audit\Authorship;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\I18n\I18nText;
use App\Support\Time\AppTime;
use App\Traits\AppliesSafeSorting;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BookingEventController extends Controller
{
    use AppliesSafeSorting, LogsActivity;

    /** @description Default and largest page of the list. */
    private const PER_PAGE = 15;
    private const MAX_PER_PAGE = 100;

    /**
     * @description Fields of the filter builder of the list.
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id'         => ListField::number('id'),
            'name'       => ListField::text('name'),
            'location'   => ListField::text('location'),
            'status'     => ListField::choice('status', BookingEvent::STATUSES),
            'visibility' => ListField::choice('visibility', BookingEvent::VISIBILITIES),
            'mode'       => ListField::choice('mode', BookingEvent::MODES),
            'created_at' => ListField::date('created_at'),
        ];
    }

    /**
     * @description The events with the number of their upcoming reservations.
     * @param Request $request search, status, visibility, filter conditions, sort_by / sort_direction,
     *   page / per_page, no_pagination.
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->withUpcomingCount(BookingEvent::query());

        if ($request->filled('search')) {
            $text = (string) $request->input('search');
            $query->where(function (Builder $group) use ($text) {
                foreach (['name', 'location', 'slug'] as $column) {
                    Like::contains($group, $column, $text, 'or');
                }
            });
        }
        foreach (['status', 'visibility', 'mode'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, (string) $request->input($field));
            }
        }
        ListFilter::apply($query, $request, $this->filterFields());
        $this->applySorting($query, $request, 'name', 'asc');

        if (filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN)) {
            return $this->respond(BookingEventResource::collection($query->get()));
        }
        $perPage = max(1, min(self::MAX_PER_PAGE, (int) $request->input('per_page', self::PER_PAGE)));

        return $this->respondPaginated($query->paginate($perPage), BookingEventResource::class);
    }

    /**
     * @description One event with its rules and exceptions.
     * @param int $id
     * @return JsonResponse
     */
    public function show(int $id): JsonResponse
    {
        return $this->respond(new BookingEventResource($this->withUpcomingCount(BookingEvent::with(['rules', 'exceptions']))->findOrFail($id)));
    }

    /**
     * @description Creates an event (a free slug of its name when none is sent).
     * @param SaveBookingEventRequest $request
     * @return JsonResponse 201 with the event; 422 over the limit of events.
     */
    public function store(SaveBookingEventRequest $request): JsonResponse
    {
        if (BookingEvent::count() >= (int) config('booking.max_events', 200)) {
            return response()->json(['message' => 'The most reservation events were reached.', 'errors' => ['name' => ['The most reservation events were reached.']]], 422);
        }
        $validated = $this->withCleanTexts($request->validated());
        $validated['slug'] ??= $this->freeSlug((string) ($validated['name_i18n'][BookingLanguage::PRIMARY] ?? $validated['name']));

        $event = DB::transaction(function () use ($validated) {
            $event = BookingEvent::create(collect($validated)->except(['rules', 'exceptions'])->all());
            $this->saveTimes($event, $validated);

            return $event;
        });

        $this->logAction($request, BookingLog::class, 'event_created', 'BookingEvent',
            "Created the reservation event \"{$event->name}\" (ID: {$event->id}).", $event->id, 'BookingEvent');

        return $this->respond(new BookingEventResource($event->fresh(['rules', 'exceptions'])), 201);
    }

    /**
     * @description Saves an event as one whole (the sent rules / exceptions replace the stored ones).
     * @param SaveBookingEventRequest $request
     * @param int $id
     * @return JsonResponse
     */
    public function update(SaveBookingEventRequest $request, int $id): JsonResponse
    {
        $event = BookingEvent::with(['rules', 'exceptions'])->findOrFail($id);
        $validated = $this->withCleanTexts($request->validated());

        $timesChanged = DB::transaction(function () use ($event, $validated) {
            $event->fill(collect($validated)->except(['rules', 'exceptions'])->all());
            $event->save();

            return $this->saveTimes($event, $validated);
        });

        // the Czech copies follow their texts per language - named once, by the text per language
        $changed = array_keys(array_diff_key($event->getChanges(), array_flip(['updated_at', ...Authorship::COLUMNS, ...BookingEvent::HISTORY_SKIPPED])));
        if ($timesChanged !== []) {
            $changed = array_merge($changed, $timesChanged);
        }
        if ($changed !== []) {
            $this->logAction($request, BookingLog::class, 'event_updated', 'BookingEvent',
                "Updated the reservation event \"{$event->name}\" (ID: {$event->id}): " . implode(', ', $changed) . '.', $event->id, 'BookingEvent');
        }

        return $this->respond(new BookingEventResource($event->fresh(['rules', 'exceptions'])));
    }

    /**
     * @description The texts per language cleaned (plain text, only the languages of the
     *   reservations, empty ones left out); a text per language wins over its former single
     *   field sent with it.
     * @param array<string, mixed> $validated
     * @return array<string, mixed>
     */
    private function withCleanTexts(array $validated): array
    {
        foreach (BookingEvent::TEXTS as $column => [$i18nColumn, $max, $multiline]) {
            if (!array_key_exists($i18nColumn, $validated)) {
                continue;
            }
            $texts = I18nText::clean($validated[$i18nColumn], $max, $multiline, BookingLanguage::codes());
            $validated[$i18nColumn] = $texts === [] ? null : $texts;
            unset($validated[$column]);
        }

        return $validated;
    }

    /**
     * @description A new link token - the old link stops working.
     * @param Request $request
     * @param int $id
     * @return JsonResponse The event with the new link.
     */
    public function regenerateToken(Request $request, int $id): JsonResponse
    {
        $event = BookingEvent::findOrFail($id);
        $event->forceFill(['link_token' => BookingEvent::newToken()])->save();
        $this->logAction($request, BookingLog::class, 'event_link_regenerated', 'BookingEvent',
            "New link of the reservation event \"{$event->name}\" (ID: {$event->id}) - the old one no longer works.", $event->id, 'BookingEvent');

        return $this->respond(new BookingEventResource($event->fresh(['rules', 'exceptions'])));
    }

    /**
     * @description Deletes an event without upcoming reservations (its past ones go with it).
     * @param Request $request
     * @param int $id
     * @return JsonResponse 200; 409 BOOKING_HAS_UPCOMING with their number.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $event = BookingEvent::findOrFail($id);
        $upcoming = $this->upcomingCount($event);
        if ($upcoming > 0) {
            return response()->json([
                'message'    => 'The event has upcoming reservations - cancel them or archive the event.',
                'error_code' => 'BOOKING_HAS_UPCOMING',
                'upcoming'   => $upcoming,
            ], 409);
        }
        $this->deleteEvent($request, $event);

        return $this->respond(['deleted' => true]);
    }

    /**
     * @description Deletes several events at once (the selection of the list): the ones without an
     *   upcoming reservation go with their past reservations (each logged as a single deletion);
     *   the others and the unknown ids are skipped.
     * @param Request $request ids (1-200 integers)
     * @return JsonResponse {deleted_count, skipped_count, requested} - the answer the bulk action
     *   of the table expects.
     */
    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids'   => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
        ]);
        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));
        $deleted = 0;
        foreach (BookingEvent::query()->whereIn('id', $ids)->get() as $event) {
            if ($this->upcomingCount($event) === 0) {
                $this->deleteEvent($request, $event);
                $deleted++;
            }
        }

        return $this->respond(['deleted_count' => $deleted, 'skipped_count' => count($ids) - $deleted, 'requested' => count($ids)]);
    }

    /**
     * @description Number of the upcoming confirmed reservations (they block a deletion).
     * @param BookingEvent $event
     * @return int
     */
    private function upcomingCount(BookingEvent $event): int
    {
        return $event->reservations()->where('status', BookingReservation::STATUS_CONFIRMED)->where('starts_at', '>', Carbon::now())->count();
    }

    /**
     * @description Deletes an event with its (past and cancelled) reservations in one transaction
     *   and logs it.
     * @param Request $request
     * @param BookingEvent $event
     * @return void
     */
    private function deleteEvent(Request $request, BookingEvent $event): void
    {
        $past = $event->reservations()->count();
        DB::transaction(function () use ($event) {
            // one by one: the history of every reservation is written (HasHistory)
            $event->reservations()->get()->each->delete();
            $event->delete();
        });
        $this->logAction($request, BookingLog::class, 'event_deleted', 'BookingEvent',
            "Deleted the reservation event \"{$event->name}\" (ID: {$event->id}) with {$past} past reservation(s).", $event->id, 'BookingEvent');
    }

    /**
     * @description The times of a day range for a new reservation of the administration: the
     *   window ignored (never the past), full times included with 0 places.
     * @param Request $request from, to, duration?, persons?
     * @param int $id
     * @return JsonResponse {days, zone}; 422 BOOKING_EVENT_ARCHIVED (an archived event takes no reservations).
     */
    public function availability(Request $request, int $id): JsonResponse
    {
        $event = BookingEvent::with(['rules', 'exceptions'])->findOrFail($id);
        if ($event->status === BookingEvent::STATUS_ARCHIVED) {
            return response()->json(['message' => 'An archived event takes no reservations.', 'error_code' => 'BOOKING_EVENT_ARCHIVED'], 422);
        }
        $validated = $request->validate([
            'from'     => 'required|date_format:Y-m-d',
            'to'       => 'required|date_format:Y-m-d|after_or_equal:from',
            'duration' => 'sometimes|nullable|integer|min:1',
            'persons'  => 'sometimes|integer|min:1|max:' . (int) config('booking.max_persons', 100),
        ]);
        if (Carbon::createFromFormat('!Y-m-d', $validated['from'])->diffInDays(Carbon::createFromFormat('!Y-m-d', $validated['to'])) >= (int) config('booking.availability_max_days', 42)) {
            return response()->json(['message' => 'The range of days is too long.', 'errors' => ['to' => ['The range of days is too long.']]], 422);
        }
        $duration = isset($validated['duration']) ? (int) $validated['duration'] : null;
        if ($event->mode === BookingEvent::MODE_DURATION && $duration !== null && !in_array($duration, $event->durationOptions(), true)) {
            return response()->json(['message' => 'This length of stay is not offered.', 'errors' => ['duration' => ['This length of stay is not offered.']]], 422);
        }

        return $this->respond([
            'days' => (new Availability($event))->days($validated['from'], $validated['to'], $duration, (int) ($validated['persons'] ?? 1), true),
            // the times are wall times of the place of the event - the dialog notes another zone of the browser
            'zone' => AppTime::displayZone(),
        ]);
    }

    /**
     * @description Adds the number of the upcoming confirmed reservations (`upcoming_count`) - the
     *   list and the detail (deleting is refused while there are some).
     * @param Builder $query Query of the events.
     * @return Builder
     */
    private function withUpcomingCount(Builder $query): Builder
    {
        return $query->withCount(['reservations as upcoming_count' => fn (Builder $q) => $q
            ->where('status', BookingReservation::STATUS_CONFIRMED)
            ->where('starts_at', '>', Carbon::now())]);
    }

    /**
     * @description Replaces the rules and / or the exceptions that were sent; a change is written
     *   to the history of the event as the lists of the times before and after (EventTimes).
     * @param BookingEvent $event
     * @param array<string, mixed> $validated
     * @return array<int, string> What changed: "rules" and / or "exceptions".
     */
    private function saveTimes(BookingEvent $event, array $validated): array
    {
        $changed = [];
        if (array_key_exists('rules', $validated)) {
            $new = collect($validated['rules'])->map(fn (array $r) => [
                'weekday'          => (int) $r['weekday'],
                'start_time'       => (string) $r['start_time'],
                'end_time'         => $event->mode === BookingEvent::MODE_DURATION ? ($r['end_time'] ?? null) : null,
                'duration_minutes' => $event->mode === BookingEvent::MODE_SLOTS ? (int) ($r['duration_minutes'] ?? 0) : null,
            ])->sortBy(fn (array $r) => sprintf('%d %s %s', $r['weekday'], $r['start_time'], $r['end_time'] ?? $r['duration_minutes']))->values();
            $old = $event->rules()->get(['weekday', 'start_time', 'end_time', 'duration_minutes'])
                ->map(fn ($r) => $r->only(['weekday', 'start_time', 'end_time', 'duration_minutes']))->values();
            if ($new->toJson() !== $old->toJson()) {
                $event->rules()->delete();
                $event->rules()->createMany($new->all());
                $changed[] = 'rules';
                EventTimes::noteChange($event, 'rules', EventTimes::ruleLabels($old), EventTimes::ruleLabels($new));
            }
        }
        if (array_key_exists('exceptions', $validated)) {
            $new = collect($validated['exceptions'])->map(fn (array $e) => [
                'date'   => (string) $e['date'],
                'closed' => (bool) $e['closed'],
                'rules'  => (bool) $e['closed'] ? null : array_values(array_map(fn (array $r) => array_filter([
                    'start_time'       => (string) $r['start_time'],
                    'end_time'         => $r['end_time'] ?? null,
                    'duration_minutes' => isset($r['duration_minutes']) ? (int) $r['duration_minutes'] : null,
                ], fn ($v) => $v !== null), (array) ($e['rules'] ?? []))),
                'note'   => $e['note'] ?? null,
            ])->sortBy('date')->values();
            $old = $event->exceptions()->get()->map(fn ($e) => [
                'date' => $e->date->format('Y-m-d'), 'closed' => $e->closed, 'rules' => $e->rules, 'note' => $e->note,
            ])->values();
            if ($new->toJson() !== $old->toJson()) {
                $event->exceptions()->delete();
                $event->exceptions()->createMany($new->all());
                $changed[] = 'exceptions';
                EventTimes::noteChange($event, 'exceptions', EventTimes::exceptionLabels($old), EventTimes::exceptionLabels($new));
            }
        }

        return $changed;
    }

    /**
     * @description A free slug made of a name ("Konzultace u nás" → "konzultace-u-nas", then
     *   "-2", "-3" …); never a link token.
     * @param string $name
     * @return string
     */
    private function freeSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 70, '') ?: 'rezervace';
        if (preg_match(BookingEvent::TOKEN_PATTERN, $base)) {
            $base = "r-{$base}";
        }
        $slug = $base;
        for ($n = 2; BookingEvent::where('slug', $slug)->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }
}
