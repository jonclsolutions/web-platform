<?php
/**
 * @file BookingFixtures.php
 * @path api/tests/Apps/Booking/Support/BookingFixtures.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shared test data of JS Rezervace: an event with its weekly rules / exceptions and a
 *   reservation at a local time of the installation (Europe/Prague in the tests).
 * @dependencies BookingEvent, BookingReservation.
 */

namespace Tests\Apps\Booking\Support;

use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingReservation;
use Illuminate\Support\Carbon;

trait BookingFixtures
{
    /** @description Zone of the installation in the tests. */
    protected string $zone = 'Europe/Prague';

    /**
     * @description Sets the zone of the installation and the current moment (a local time).
     * @param string $localNow "Y-m-d H:i" in the zone.
     * @return void
     */
    protected function atLocal(string $localNow): void
    {
        config(['app.display_timezone' => $this->zone]);
        Carbon::setTestNow(Carbon::createFromFormat('Y-m-d H:i', $localNow, $this->zone)->utc());
    }

    /**
     * @description An event with weekly rules and exceptions.
     * @param array<string, mixed> $attributes Attributes of the event (over the defaults: slots,
     *   capacity 1, no notice, 60 days ahead).
     * @param array<int, array<string, mixed>> $rules Weekly rules (weekday, start_time, end_time / duration_minutes).
     * @param array<int, array<string, mixed>> $exceptions Exceptions (date, closed, rules).
     * @return BookingEvent
     */
    protected function event(array $attributes = [], array $rules = [], array $exceptions = []): BookingEvent
    {
        static $n = 0;
        $n++;
        $event = BookingEvent::create(array_merge([
            'name' => "Event {$n}", 'slug' => "event-{$n}", 'visibility' => BookingEvent::VISIBILITY_PUBLIC, 'min_notice_minutes' => 0, 'max_days_ahead' => 60,
        ], $attributes));
        foreach ($rules as $rule) {
            $event->rules()->create($rule);
        }
        foreach ($exceptions as $exception) {
            $event->exceptions()->create($exception);
        }

        return $event->fresh(['rules', 'exceptions']);
    }

    /**
     * @description A reservation of the event at a local time.
     * @param BookingEvent $event
     * @param string $localStart "Y-m-d H:i".
     * @param int $minutes Length.
     * @param array<string, mixed> $attributes Over the defaults (confirmed, 1 person).
     * @return BookingReservation
     */
    protected function reserve(BookingEvent $event, string $localStart, int $minutes, array $attributes = []): BookingReservation
    {
        $start = Carbon::createFromFormat('Y-m-d H:i', $localStart, $this->zone)->utc();

        return BookingReservation::create(array_merge([
            'event_id' => $event->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes($minutes),
            'name' => 'Jana Nováková', 'email' => 'jana@example.com',
        ], $attributes));
    }

    /**
     * @description The slots of one day of an availability answer as "HH:MM-HH:MM:available:free".
     * @param array<int, array<string, mixed>> $days
     * @param string $date
     * @return array<int, string>
     */
    protected function slotsOf(array $days, string $date): array
    {
        foreach ($days as $day) {
            if ($day['date'] === $date) {
                return array_map(fn (array $s) => "{$s['start']}-{$s['end']}:{$s['available']}:" . ($s['free'] ? 'y' : 'n'), $day['slots']);
            }
        }

        return [];
    }
}
