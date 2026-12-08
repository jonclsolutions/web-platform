<?php

/**
 * @file DemoBookingDataCommand.php
 * @path app/Apps/Booking/Console/DemoBookingDataCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Demo data of JS Rezervace for a visual check on a LOCAL installation
 *   (`php artisan demo:booking`): two demo events (a consultation booked per reservation, a sauna
 *   booked by persons) with their reservations over the last days, today and the next week -
 *   most of the past ones attended, some no-shows and cancellations, a few of the last days still
 *   waiting for their result -, and the reservation log (made, changed, cancelled reservations,
 *   now and then an error). The rules of DemoDataCommand apply (local only, invented details);
 *   the demo events are archived and reachable only by their link, so the public pages offer
 *   nothing new. The marks: the name of a demo event starts with "[demo] " (its reservations go
 *   with it), so do the descriptions of the log rows.
 * @usage php artisan demo:booking [--days=180] [--remove]
 * @dependencies DemoDataCommand, BookingEvent, BookingReservation, BookingLog.
 */

namespace App\Apps\Booking\Console;

use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use App\Console\Commands\Demo\DemoDataCommand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class DemoBookingDataCommand extends DemoDataCommand
{
    /** @var string */
    protected $signature = 'demo:booking
        {--days=180 : How many days back the data reach (7-365)}
        {--remove : Only delete the demo data, write nothing}';

    /** @var string */
    protected $description = 'Fill the reservations with demo data for a visual check (local installation only)';

    /** @description Days ahead with demo reservations (upcoming ones). */
    private const DAYS_AHEAD = 7;

    /** @description Invented visitors. */
    private const NAMES = ['Jana Malá', 'Petr Veselý', 'Lenka Horáková', 'Karel Novák', 'Ivana Černá', 'Michal Beneš', 'Zuzana Králová', 'David Pokorný'];

    /** @description See DemoDataCommand::removeDemo(). */
    protected function removeDemo(): int
    {
        $events = BookingEvent::query()->where('name', 'like', '[demo] %')->pluck('id');

        return BookingReservation::query()->whereIn('event_id', $events)->delete()
            + BookingEvent::query()->whereIn('id', $events)->delete()
            + BookingLog::query()->where('description', 'like', '[demo] %')->delete();
    }

    /** @description See DemoDataCommand::writeDemo(). */
    protected function writeDemo(int $days): string
    {
        $events = [
            $this->event('Konzultace', 'reservations', 1),
            $this->event('Sauna', 'persons', 6),
        ];
        $authors = $this->authors() ?: ['system'];
        $reservations = [];
        $logs = [];
        $this->dayLoop($days + self::DAYS_AHEAD, function (Carbon $day, bool $weekend, float $growth, int $back) use ($events, $authors, &$reservations, &$logs) {
            // the loop runs DAYS_AHEAD days further - those are the upcoming days
            $day = $day->copy()->addDays(self::DAYS_AHEAD);
            $offset = $back - self::DAYS_AHEAD;
            for ($i = 0, $n = (int) round(($weekend ? 2 : 4) * $growth) + mt_rand(0, 2); $i < $n; $i++) {
                [$eventId, $unit] = $this->pick($events);
                $start = $day->copy()->setTime(mt_rand(8, 18), $this->pick([0, 30]));
                $made = $start->copy()->subDays(mt_rand(0, 10))->subHours(mt_rand(1, 20));
                // an upcoming reservation was made some time in the last three days (not all in the last hour)
                $made = $made->greaterThan(now()) ? now()->subMinutes(mt_rand(30, 4320)) : $made;
                $status = $this->status($start, $offset);
                $row = [
                    'event_id' => $eventId, 'starts_at' => $start->copy()->utc(), 'ends_at' => $start->copy()->addHour()->utc(),
                    'persons' => $unit === 'persons' ? mt_rand(1, 4) : 1, 'name' => $this->pick(self::NAMES),
                    'email' => 'host' . (count($reservations) + 1) . '@' . self::DEMO_DOMAIN, 'lang' => 'cz', 'status' => $status,
                    'source' => mt_rand(0, 99) < 80 ? 'public' : 'admin', 'cancelled_at' => null,
                    'created_at' => $made->copy()->utc(), 'updated_at' => $made->copy()->utc(),
                ];
                if (in_array($status, BookingReservation::CANCELLED, true)) {
                    $row['cancelled_at'] = $this->past($made->copy()->addHours(mt_rand(2, 48))->min($start))->utc();
                    $logs[] = $this->logRow('BookingReservation', 'reservation_cancelled', 'Reservation cancelled', Carbon::parse($row['cancelled_at'])->setTimezone($start->getTimezone()));
                }
                $reservations[] = $row;
                $logs[] = $this->logRow('BookingReservation', 'reservation_created', 'Reservation created', $made, $row['source'] === 'admin' ? $this->pick($authors) : 'system');
            }
            if ($offset >= 0 && !$weekend && mt_rand(0, 2) === 0) {
                $logs[] = $this->logRow('BookingEvent', 'event_updated', 'Event updated', $this->moment($day), $this->pick($authors));
            }
            if ($offset === 0 || ($offset > 0 && mt_rand(0, 19) === 0)) {
                $logs[] = $this->logRow('BookingReservation', 'error', 'Confirmation e-mail failed (timeout)', $offset === 0 ? $this->past(now()->subHours(3)) : $this->moment($day, 0, 1439));
            }
        });

        return sprintf('2 events, %d reservations, %d log rows',
            $this->insertRows(BookingReservation::class, $reservations),
            $this->insertRows(BookingLog::class, array_values(array_filter($logs, fn (array $row) => $row['created_at'] <= now()))));
    }

    /**
     * @description A demo event: archived and reachable only by its link (the public pages offer
     *   nothing new).
     * @param string $name Name (the mark is added).
     * @param string $unit reservations | persons.
     * @param int $capacity Capacity of one slot.
     * @return array{0: int, 1: string} Id of the event and its unit.
     */
    private function event(string $name, string $unit, int $capacity): array
    {
        $id = BookingEvent::query()->insertGetId([
            'name' => self::DEMO_MARK . $name, 'slug' => 'demo-' . Str::slug($name) . '-' . Str::lower(Str::random(6)),
            'link_token' => Str::random(32), 'visibility' => BookingEvent::VISIBILITY_LINK, 'status' => BookingEvent::STATUS_ARCHIVED,
            'capacity' => $capacity, 'capacity_unit' => $unit, 'max_persons' => $unit === 'persons' ? 4 : null,
            'created_at' => now()->utc(), 'updated_at' => now()->utc(),
        ]);

        return [$id, $unit];
    }

    /**
     * @description State of a reservation by its start: upcoming and today's are confirmed (some
     *   cancelled); of the last days some still wait for their result; older ones mostly
     *   attended, some no-shows and cancellations.
     * @param Carbon $start Start of the reservation.
     * @param int $offset Days back (negative = ahead).
     * @return string
     */
    private function status(Carbon $start, int $offset): string
    {
        $roll = mt_rand(0, 99);
        if ($roll < 9) {
            return $this->pick(BookingReservation::CANCELLED);
        }
        if ($start->isFuture() || $offset < 0) {
            return BookingReservation::STATUS_CONFIRMED;
        }
        if ($offset <= 3 && $roll < 30) {
            return BookingReservation::STATUS_CONFIRMED;
        }

        return $roll < 17 ? BookingReservation::STATUS_NO_SHOW : BookingReservation::STATUS_ATTENDED;
    }
}
