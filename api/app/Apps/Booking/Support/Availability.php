<?php
/**
 * @file Availability.php
 * @path app/Apps/Booking/Support/Availability.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The free times of one reservation event - the one place that knows what an event
 *   offers and how much of it is taken:
 *   - the times of a day: the exception of that date (closed / its own times), else the weekly
 *     rules of its weekday; the mode `slots` offers each rule as one slot (start + length), the
 *     mode `duration` offers starts every `slot_step_minutes` inside each opening interval for the
 *     chosen length of stay, so that the stay ends by the end of the interval;
 *   - the window: a start at least `min_notice_minutes` from now and on a day at most
 *     `max_days_ahead` days after today (the administration may ignore it, never the past);
 *   - the capacity: the places taken by the reservations that are not cancelled and overlap the
 *     time - at the busiest moment of the time, so a stay of 18:00-19:30 takes a place in every
 *     time it overlaps; one reservation takes 1 place, or its persons when the event counts persons.
 * @note Times of the rules are local times of the installation (AppTime::displayZone()) - a day
 *   with a change of the clock keeps 09:00 at 09:00; a local time that does not exist that day
 *   (02:30 when the clock jumps to 03:00) is not offered, a local time that happens twice (the
 *   clock goes back) is the later one. Intervals are compared as [start, end):
 *   a reservation ending at 11:00 does not overlap one starting at 11:00.
 * @note The pause (global / of the event) is not checked here - the public controller refuses the
 *   reservations, the administration may still book.
 * @dependencies BookingEvent (rules, exceptions), BookingReservation, AppTime.
 */

namespace App\Apps\Booking\Support;

use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingReservation;
use App\Support\Time\AppTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class Availability
{
    /** @description Why a time cannot be booked (check()). */
    public const NOT_OFFERED = 'not_offered';
    public const OUTSIDE_WINDOW = 'outside_window';
    public const FULL = 'full';

    /** @description Zone of the rules (the installation). */
    private readonly string $zone;

    /** @description The moment the window is counted from. */
    private readonly Carbon $now;

    /**
     * @param BookingEvent $event The event (its rules and exceptions are loaded when missing).
     * @param Carbon|null $now The moment of the window (default: now).
     */
    public function __construct(private readonly BookingEvent $event, ?Carbon $now = null)
    {
        $this->zone = AppTime::displayZone();
        $this->now = ($now ?? Carbon::now())->copy()->utc();
        $this->event->loadMissing(['rules', 'exceptions']);
    }

    /**
     * @description The times of the days from–to with their free places.
     * @param string $from First day "Y-m-d" (local).
     * @param string $to Last day "Y-m-d" (local, at least $from).
     * @param int|null $duration Length of stay in minutes (mode duration; null = the first offered one).
     * @param int $persons Persons of the reservation (counts only when the event counts persons).
     * @param bool $ignoreWindow The administration: ignore the notice and the furthest day (not the past).
     * @param int|null $exceptReservation A reservation left out of the taken places (its own change).
     * @return array<int, array{date: string, slots: array<int, array<string, mixed>>}> Days in order,
     *   each with its times: start / end (local "HH:MM"), starts_at / ends_at (ISO UTC), available
     *   (free places), free (enough for this reservation).
     */
    public function days(string $from, string $to, ?int $duration = null, int $persons = 1, bool $ignoreWindow = false, ?int $exceptReservation = null): array
    {
        $first = Carbon::createFromFormat('!Y-m-d', $from, $this->zone);
        $last = Carbon::createFromFormat('!Y-m-d', $to, $this->zone);
        if ($first === false || $last === false || $last->lt($first)) {
            return [];
        }

        $candidates = [];
        for ($day = $first->copy(); $day->lte($last); $day->addDay()) {
            $candidates[$day->format('Y-m-d')] = array_values(array_filter(
                $this->timesOfDay($day->format('Y-m-d'), $duration),
                fn (array $time) => $this->inWindow($time['starts_at'], $ignoreWindow),
            ));
        }

        $all = array_merge(...array_values($candidates));
        $taken = $all === [] ? collect() : $this->takenBetween(
            min(array_map(fn (array $t) => $t['starts_at'], $all)),
            max(array_map(fn (array $t) => $t['ends_at'], $all)),
            $exceptReservation,
        );
        $units = $this->event->unitsOf($persons);
        // the reservations by their local days: a time looks only at the reservations of its own
        // day(s), not at all of the range (audit 2026-12-04 B10 - long ranges, many reservations)
        $byDay = $this->byDay($taken);

        $days = [];
        foreach ($candidates as $date => $times) {
            $days[] = ['date' => $date, 'slots' => array_map(function (array $time) use ($byDay, $units) {
                $pool = $this->poolOf($byDay, $time['starts_at'], $time['ends_at']);
                $available = max(0, $this->event->capacity - $this->usedDuring($pool, $time['starts_at'], $time['ends_at']));

                return [
                    'start'     => $time['starts_at']->copy()->setTimezone($this->zone)->format('H:i'),
                    'end'       => $time['ends_at']->copy()->setTimezone($this->zone)->format('H:i'),
                    'starts_at' => AppTime::api($time['starts_at']),
                    'ends_at'   => AppTime::api($time['ends_at']),
                    'available' => $available,
                    'free'      => $available >= $units,
                ];
            }, $times)];
        }

        return $days;
    }

    /**
     * @description Whether one time may be booked now: it is offered (a time of its day), it lies in
     *   the window (unless ignored) and it has enough free places (unless the capacity is ignored).
     *   Call it inside the transaction that locked the event, right before saving.
     * @param Carbon $startsAt Start (any zone).
     * @param int|null $duration Length of stay (mode duration; the slot gives it in the mode slots).
     * @param int $persons Persons of the reservation.
     * @param bool $ignoreWindow The administration: ignore the notice and the furthest day.
     * @param bool $ignoreCapacity The administration over the capacity (after a warning).
     * @param int|null $exceptReservation A reservation left out of the taken places.
     * @return array{ok: bool, reason: string|null, ends_at: Carbon|null, available: int}
     */
    public function check(Carbon $startsAt, ?int $duration, int $persons = 1, bool $ignoreWindow = false, bool $ignoreCapacity = false, ?int $exceptReservation = null): array
    {
        $start = $startsAt->copy()->utc();
        $time = $this->offered($start, $duration);
        if ($time === null) {
            return ['ok' => false, 'reason' => self::NOT_OFFERED, 'ends_at' => null, 'available' => 0];
        }
        if (!$this->inWindow($start, $ignoreWindow)) {
            return ['ok' => false, 'reason' => self::OUTSIDE_WINDOW, 'ends_at' => $time['ends_at'], 'available' => 0];
        }

        $taken = $this->takenBetween($start, $time['ends_at'], $exceptReservation);
        $available = max(0, $this->event->capacity - $this->usedDuring($taken, $start, $time['ends_at']));
        if (!$ignoreCapacity && $available < $this->event->unitsOf($persons)) {
            return ['ok' => false, 'reason' => self::FULL, 'ends_at' => $time['ends_at'], 'available' => $available];
        }

        return ['ok' => true, 'reason' => null, 'ends_at' => $time['ends_at'], 'available' => $available];
    }

    /**
     * @description Whether the event offers a time with this start and end at all - no window, no
     *   capacity (a reservation made before the rules changed is "outside the schedule").
     * @param Carbon $startsAt Start.
     * @param Carbon $endsAt End.
     * @return bool
     */
    public function offers(Carbon $startsAt, Carbon $endsAt): bool
    {
        $minutes = (int) round(($endsAt->getTimestamp() - $startsAt->getTimestamp()) / 60);
        $time = $this->offered($startsAt->copy()->utc(), $this->event->mode === BookingEvent::MODE_DURATION ? $minutes : null);

        return $time !== null && $time['ends_at']->equalTo($endsAt->copy()->utc());
    }

    /**
     * @description The offered time starting exactly at this moment (on its local day), or null.
     * @param Carbon $start Start (UTC).
     * @param int|null $duration Length of stay (mode duration).
     * @return array{starts_at: Carbon, ends_at: Carbon}|null
     */
    private function offered(Carbon $start, ?int $duration): ?array
    {
        if ($this->event->mode === BookingEvent::MODE_DURATION && !in_array($duration, $this->event->durationOptions(), true)) {
            return null;
        }
        $day = $start->copy()->setTimezone($this->zone)->format('Y-m-d');
        foreach ($this->timesOfDay($day, $duration) as $time) {
            if ($time['starts_at']->equalTo($start)) {
                return $time;
            }
        }

        return null;
    }

    /**
     * @description The times one local day offers (no window, no capacity), ordered by the start,
     *   without duplicates.
     * @param string $day "Y-m-d".
     * @param int|null $duration Length of stay (mode duration; null = the first offered one).
     * @return array<int, array{starts_at: Carbon, ends_at: Carbon}>
     */
    private function timesOfDay(string $day, ?int $duration): array
    {
        $exception = $this->event->exceptions->first(fn ($e) => $e->date->format('Y-m-d') === $day);
        if ($exception !== null && $exception->closed) {
            return [];
        }
        $rules = $exception !== null
            ? array_values((array) ($exception->rules ?? []))
            : $this->event->rules->where('weekday', Carbon::createFromFormat('!Y-m-d', $day, $this->zone)->isoWeekday())
                ->map(fn ($rule) => $rule->only(['start_time', 'end_time', 'duration_minutes']))->values()->all();

        $times = [];
        foreach ($rules as $rule) {
            $start = $this->localMoment($day, (string) ($rule['start_time'] ?? ''));
            if ($start === null) {
                continue;
            }
            if ($this->event->mode === BookingEvent::MODE_SLOTS) {
                $length = (int) ($rule['duration_minutes'] ?? 0);
                if ($length > 0) {
                    $times[] = ['starts_at' => $start, 'ends_at' => $start->copy()->addMinutes($length)];
                }
                continue;
            }
            $length = $duration ?? ($this->event->durationOptions()[0] ?? 0);
            $step = (int) ($this->event->slot_step_minutes ?? 0);
            $end = $this->localMoment($day, (string) ($rule['end_time'] ?? ''), true);
            if ($length <= 0 || $step <= 0 || $end === null) {
                continue;
            }
            for ($at = $start->copy(); $at->copy()->addMinutes($length)->lte($end); $at->addMinutes($step)) {
                $times[] = ['starts_at' => $at->copy(), 'ends_at' => $at->copy()->addMinutes($length)];
            }
        }

        usort($times, fn (array $a, array $b) => [$a['starts_at']->getTimestamp(), $a['ends_at']->getTimestamp()] <=> [$b['starts_at']->getTimestamp(), $b['ends_at']->getTimestamp()]);
        $unique = [];
        foreach ($times as $time) {
            $unique[$time['starts_at']->getTimestamp() . '-' . $time['ends_at']->getTimestamp()] = $time;
        }

        return array_values($unique);
    }

    /**
     * @description The UTC moment of a local time of a day; null when the time is invalid or does
     *   not exist that day (the clock jumps over it). "24:00" is the end of the day (only as an
     *   end of an interval).
     * @param string $day "Y-m-d".
     * @param string $time "HH:MM".
     * @param bool $end Whether "24:00" is allowed.
     * @return Carbon|null
     */
    private function localMoment(string $day, string $time, bool $end = false): ?Carbon
    {
        if ($end && $time === '24:00') {
            return Carbon::createFromFormat('!Y-m-d', $day, $this->zone)->addDay()->utc();
        }
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time)) {
            return null;
        }
        $local = Carbon::createFromFormat('!Y-m-d H:i', "{$day} {$time}", $this->zone);
        if ($local === false || $local->format('Y-m-d H:i') !== "{$day} {$time}") {
            return null;
        }

        return $local->utc();
    }

    /**
     * @description Whether a start lies in the window of booking: never in the past; unless the
     *   window is ignored, at least the notice from now and on a day at most max_days_ahead days
     *   after today (local days).
     * @param Carbon $start Start (UTC).
     * @param bool $ignoreWindow
     * @return bool
     */
    private function inWindow(Carbon $start, bool $ignoreWindow): bool
    {
        if ($start->lte($this->now)) {
            return false;
        }
        if ($ignoreWindow) {
            return true;
        }
        if ($start->lt($this->now->copy()->addMinutes($this->event->min_notice_minutes))) {
            return false;
        }
        $lastDay = $this->now->copy()->setTimezone($this->zone)->startOfDay()->addDays($this->event->max_days_ahead)->format('Y-m-d');

        return $start->copy()->setTimezone($this->zone)->format('Y-m-d') <= $lastDay;
    }

    /**
     * @description The reservations that take places and overlap [from, to).
     * @param Carbon $from
     * @param Carbon $to
     * @param int|null $except A reservation left out.
     * @return Collection<int, array{start: int, end: int, units: int}>
     */
    private function takenBetween(Carbon $from, Carbon $to, ?int $except): Collection
    {
        return BookingReservation::query()
            ->where('event_id', $this->event->id)
            ->takingPlace()
            ->where('starts_at', '<', $to->copy()->utc())
            ->where('ends_at', '>', $from->copy()->utc())
            ->when($except !== null, fn ($q) => $q->where('id', '!=', $except))
            ->get(['starts_at', 'ends_at', 'persons'])
            ->map(fn (BookingReservation $r) => [
                'start' => $r->starts_at->getTimestamp(),
                'end'   => $r->ends_at->getTimestamp(),
                'units' => $this->event->unitsOf($r->persons),
            ]);
    }

    /**
     * @description The reservations by the local days they touch (a stay over midnight is on both
     *   days), each under its own key - a reservation found on two days counts once.
     * @param Collection<int, array{start: int, end: int, units: int}> $taken
     * @return array<string, array<int, array{start: int, end: int, units: int}>> Day → reservations.
     */
    private function byDay(Collection $taken): array
    {
        $days = [];
        foreach ($taken as $key => $reservation) {
            $last = Carbon::createFromTimestamp(max($reservation['start'], $reservation['end'] - 1), $this->zone)->format('Y-m-d');
            for ($day = Carbon::createFromTimestamp($reservation['start'], $this->zone)->startOfDay(); $day->format('Y-m-d') <= $last; $day->addDay()) {
                $days[$day->format('Y-m-d')][$key] = $reservation;
            }
        }

        return $days;
    }

    /**
     * @description The reservations of the local days a time touches.
     * @param array<string, array<int, array{start: int, end: int, units: int}>> $byDay byDay()
     * @param Carbon $from Start of the time.
     * @param Carbon $to End of the time.
     * @return Collection<int, array{start: int, end: int, units: int}>
     */
    private function poolOf(array $byDay, Carbon $from, Carbon $to): Collection
    {
        $pool = [];
        $last = Carbon::createFromTimestamp(max($from->getTimestamp(), $to->getTimestamp() - 1), $this->zone)->format('Y-m-d');
        for ($day = $from->copy()->setTimezone($this->zone)->startOfDay(); $day->format('Y-m-d') <= $last; $day->addDay()) {
            $pool += $byDay[$day->format('Y-m-d')] ?? [];
        }

        return collect($pool);
    }

    /**
     * @description Places taken at the busiest moment of [from, to): the taken places only grow
     *   when a reservation starts, so the start of the time and every start inside it are enough.
     * @param Collection<int, array{start: int, end: int, units: int}> $taken
     * @param Carbon $from
     * @param Carbon $to
     * @return int
     */
    private function usedDuring(Collection $taken, Carbon $from, Carbon $to): int
    {
        $a = $from->getTimestamp();
        $b = $to->getTimestamp();
        $overlapping = $taken->filter(fn (array $r) => $r['start'] < $b && $r['end'] > $a);
        if ($overlapping->isEmpty()) {
            return 0;
        }
        $moments = $overlapping->pluck('start')->filter(fn (int $s) => $s > $a)->push($a)->unique();

        return (int) $moments->map(fn (int $t) => $overlapping->filter(fn (array $r) => $r['start'] <= $t && $r['end'] > $t)->sum('units'))->max();
    }
}
