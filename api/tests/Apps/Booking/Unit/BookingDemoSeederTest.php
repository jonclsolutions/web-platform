<?php
/**
 * @file BookingDemoSeederTest.php
 * @path api/tests/Apps/Booking/Unit/BookingDemoSeederTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Tests of BookingDemoSeeder: local only, the test event with its slots and the
 *   10 reservations of every state around today, no second copy, the counting of working days.
 * @dependencies BookingDemoSeeder, BookingEvent, BookingReservation, Tests\TestCase.
 */

namespace Tests\Apps\Booking\Unit;

use App\Apps\Booking\Database\Seeders\BookingDemoSeeder;
use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingReservation;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

class BookingDemoSeederTest extends TestCase
{
    /**
     * @description Outside APP_ENV=local the seeder refuses and creates nothing.
     * @input APP_ENV production; run().
     * @output RuntimeException 'APP_ENV=local'; no event.
     */
    public function test_runs_only_locally(): void
    {
        $this->app['env'] = 'production';
        try {
            (new BookingDemoSeeder())->run();
            $this->fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('APP_ENV=local', $e->getMessage());
        }
        $this->assertSame(0, BookingEvent::query()->count());
    }

    /**
     * @description Locally: one public event with 25 slots (Mon-Fri × 5) and 10 reservations
     *   (2 cancelled with a reason and a time, 1 attended, 1 no-show, 1 by the administration,
     *   1 today), every one with a cancel token, no two taking place at the same time; a second
     *   run adds nothing.
     * @input APP_ENV local, today Wednesday 2026-12-09 10:00 Prague; run() twice.
     * @output Czech name with the English name and place; counts as above; past / today / upcoming split 3 / 1 / 6; still 1 event, 10 rows.
     */
    public function test_creates_the_test_event_once(): void
    {
        $this->app['env'] = 'local';
        $this->travelTo(Carbon::parse('2026-12-09 10:00', 'Europe/Prague'));
        (new BookingDemoSeeder())->run();
        (new BookingDemoSeeder())->run();

        $event = BookingEvent::query()->sole();
        $this->assertSame([BookingDemoSeeder::SLUG, BookingEvent::VISIBILITY_PUBLIC, 25], [$event->slug, $event->visibility, $event->rules()->count()]);
        $this->assertSame(['Konzultace (testovací)', 'Consultation (test)', 'Office, Prague'], [$event->name, $event->name_i18n['en'], $event->location_i18n['en']]);
        $rows = BookingReservation::query()->get();
        $this->assertCount(10, $rows);
        $this->assertSame(2, $rows->whereIn('status', BookingReservation::CANCELLED)->whereNotNull('cancel_reason')->whereNotNull('cancelled_at')->count());
        $this->assertSame(1, $rows->where('status', BookingReservation::STATUS_ATTENDED)->count());
        $this->assertSame(1, $rows->where('status', BookingReservation::STATUS_NO_SHOW)->count());
        $this->assertSame(1, $rows->where('source', BookingReservation::SOURCE_ADMIN)->count());
        $this->assertSame(10, $rows->whereNotNull('cancel_token_hash')->count());
        $taking = $rows->whereIn('status', BookingReservation::TAKES_PLACE)->map(fn ($r) => $r->starts_at->toIso8601String());
        $this->assertSame($taking->count(), $taking->unique()->count());

        $today = '2026-12-09';
        $day = fn ($r) => $r->starts_at->copy()->setTimezone('Europe/Prague')->toDateString();
        $this->assertSame([3, 1, 6], [
            $rows->filter(fn ($r) => $day($r) < $today)->count(),
            $rows->filter(fn ($r) => $day($r) === $today)->count(),
            $rows->filter(fn ($r) => $day($r) > $today)->count(),
        ]);
        $this->assertSame('14:00', $rows->firstWhere('name', 'Jana Nováková')->starts_at->copy()->setTimezone('Europe/Prague')->format('H:i'));
    }

    /**
     * @description Working days skip the weekend both ways; 0 is today even on a weekend.
     * @input today Friday 2026-12-04 and Sunday 2026-12-06; offsets 1, -1, 0, 3.
     * @output Mon 12-07, Thu 12-03, 12-04; Sun: 0 → 12-06, 1 → 12-07, -1 → 12-04, 3 → 12-09.
     */
    public function test_working_days(): void
    {
        $this->travelTo(Carbon::parse('2026-12-04 12:00', 'Europe/Prague'));
        $this->assertSame(['2026-12-07', '2026-12-03', '2026-12-04'], [
            BookingDemoSeeder::workingDay(1, 'Europe/Prague'),
            BookingDemoSeeder::workingDay(-1, 'Europe/Prague'),
            BookingDemoSeeder::workingDay(0, 'Europe/Prague'),
        ]);
        $this->travelTo(Carbon::parse('2026-12-06 12:00', 'Europe/Prague'));
        $this->assertSame(['2026-12-06', '2026-12-07', '2026-12-04', '2026-12-09'], [
            BookingDemoSeeder::workingDay(0, 'Europe/Prague'),
            BookingDemoSeeder::workingDay(1, 'Europe/Prague'),
            BookingDemoSeeder::workingDay(-1, 'Europe/Prague'),
            BookingDemoSeeder::workingDay(3, 'Europe/Prague'),
        ]);
    }
}
