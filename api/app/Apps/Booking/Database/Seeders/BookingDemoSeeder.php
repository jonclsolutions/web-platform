<?php
/**
 * @file BookingDemoSeeder.php
 * @path api/app/Apps/Booking/Database/Seeders/BookingDemoSeeder.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Test data of JS Rezervace for local development: one public event "Konzultace
 *   (testovací)" (slots Mon-Fri 09:00, 10:00, 11:00, 13:00, 14:00, 60 min, capacity 1) with 10
 *   reservations of invented people around today - past ones (attended, no-show, not marked),
 *   today, upcoming (one created by the administration) and cancelled ones (by the visitor, by
 *   us). Run: `./dev.sh artisan db:seed --class='App\Apps\Booking\Database\Seeders\BookingDemoSeeder'`.
 * @dependencies BookingEvent, BookingReservation, AppTime (the days and times in the zone of the
 *   installation)
 * @note Only with APP_ENV=local. Runs once: an existing test event (slug `demo-konzultace`) is
 *   left as it is - delete the event in the admin to create the data again. No e-mail is sent
 *   (the rows are written directly); the addresses are on the reserved domain example.test.
 */

namespace App\Apps\Booking\Database\Seeders;

use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingReservation;
use App\Support\Time\AppTime;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BookingDemoSeeder extends Seeder
{
    /** Address of the test event (also the mark that the data exist). */
    public const SLUG = 'demo-konzultace';

    /** Starts of the slots of every working day. */
    private const SLOT_STARTS = ['09:00', '10:00', '11:00', '13:00', '14:00'];

    /** Length of a slot in minutes. */
    private const SLOT_MINUTES = 60;

    /**
     * @description The reservations: [working day from today (0 = today, -1 = the previous working
     *   day …), start, name, e-mail, status, extra attributes].
     */
    private const RESERVATIONS = [
        [-3, '09:00', 'Petr Svoboda', 'petr.svoboda@example.test', BookingReservation::STATUS_ATTENDED, []],
        [-2, '10:00', 'Lucie Dvořáková', 'lucie.dvorakova@example.test', BookingReservation::STATUS_NO_SHOW, []],
        [-1, '11:00', 'Tomáš Černý', 'tomas.cerny@example.test', BookingReservation::STATUS_CONFIRMED, ['phone' => '+420 601 111 222']],
        [0, '14:00', 'Jana Nováková', 'jana.novakova@example.test', BookingReservation::STATUS_CONFIRMED, ['phone' => '+420 602 333 444', 'note' => 'Přijdu s kolegou, pokud to nevadí.']],
        [1, '09:00', 'Martin Procházka', 'martin.prochazka@example.test', BookingReservation::STATUS_CONFIRMED, ['source' => BookingReservation::SOURCE_ADMIN, 'admin_note' => 'Domluveno telefonicky.']],
        [1, '10:00', 'Eva Kučerová', 'eva.kucerova@example.test', BookingReservation::STATUS_CONFIRMED, []],
        [2, '11:00', 'Jakub Veselý', 'jakub.vesely@example.test', BookingReservation::STATUS_CANCELLED_CLIENT, ['cancel_reason' => 'Nestihnu to, ozvu se znovu.']],
        [3, '13:00', 'Kateřina Horáková', 'katerina.horakova@example.test', BookingReservation::STATUS_CANCELLED_ADMIN, ['cancel_reason' => 'Termín zrušen z naší strany.']],
        [5, '09:00', 'Ondřej Marek', 'ondrej.marek@example.test', BookingReservation::STATUS_CONFIRMED, ['note' => 'Prosím o parkovací místo.']],
        [8, '10:00', 'Tereza Pokorná', 'tereza.pokorna@example.test', BookingReservation::STATUS_CONFIRMED, ['phone' => '+420 603 555 666']],
    ];

    /**
     * @description Creates the test event with its slots and reservations (once).
     * @return void
     * @throws RuntimeException Outside APP_ENV=local.
     */
    public function run(): void
    {
        if (!app()->environment('local')) {
            throw new RuntimeException('BookingDemoSeeder runs only with APP_ENV=local (it creates test data).');
        }
        if (BookingEvent::query()->where('slug', self::SLUG)->exists()) {
            $this->command?->info('The test event "' . self::SLUG . '" exists already - nothing added.');
            return;
        }

        DB::transaction(function () {
            $event = BookingEvent::create([
                // Czech and English texts, so the English pages and e-mails show no Czech fallback
                // (the Czech copies `name` … follow the Czech texts - BookingEvent::syncTexts)
                'name_i18n'        => ['cz' => 'Konzultace (testovací)', 'en' => 'Consultation (test)'],
                'description_i18n' => [
                    'cz' => 'Testovací událost lokálního vývoje: hodinová konzultace ve všední dny.',
                    'en' => 'Test event of the local development: a one-hour consultation on weekdays.',
                ],
                'location_i18n'    => ['cz' => 'Kancelář, Praha', 'en' => 'Office, Prague'],
                'slug'        => self::SLUG,
                'visibility'  => BookingEvent::VISIBILITY_PUBLIC,
                'capacity'    => 1,
            ]);
            foreach (range(1, 5) as $weekday) {
                foreach (self::SLOT_STARTS as $start) {
                    $event->rules()->create(['weekday' => $weekday, 'start_time' => $start, 'duration_minutes' => self::SLOT_MINUTES]);
                }
            }

            $zone = AppTime::displayZone();
            $now = Carbon::now();
            foreach (self::RESERVATIONS as [$offset, $time, $name, $email, $status, $extra]) {
                $startsAt = Carbon::parse(self::workingDay($offset, $zone) . ' ' . $time, $zone)->utc();
                $cancelled = in_array($status, BookingReservation::CANCELLED, true);
                $reservation = new BookingReservation(array_merge([
                    'event_id'     => $event->id,
                    'starts_at'    => $startsAt,
                    'ends_at'      => $startsAt->copy()->addMinutes(self::SLOT_MINUTES),
                    'name'         => $name,
                    'email'        => $email,
                    'status'       => $status,
                    'consent_at'   => $now,
                    'cancelled_at' => $cancelled ? $now : null,
                ], $extra));
                $reservation->issueCancelToken();
                $reservation->save();
            }
        });

        $this->command?->info('Added the test event "' . self::SLUG . '" with ' . count(self::RESERVATIONS) . ' reservations.');
    }

    /**
     * @description The date of a working day (Mon-Fri) counted from today in the zone of the
     *   installation; offset 0 is today (also on a weekend).
     * @param int $offset Working days forward (+) or back (-).
     * @param string $zone Zone of the installation.
     * @return string Y-m-d.
     */
    public static function workingDay(int $offset, string $zone): string
    {
        $day = Carbon::now($zone)->startOfDay();
        $step = $offset < 0 ? -1 : 1;
        for ($left = abs($offset); $left > 0;) {
            $day->addDays($step);
            if (!$day->isWeekend()) {
                $left--;
            }
        }

        return $day->toDateString();
    }
}
