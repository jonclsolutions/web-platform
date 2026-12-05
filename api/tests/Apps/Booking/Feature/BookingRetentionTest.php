<?php
/**
 * @file BookingRetentionTest.php
 * @path api/tests/Apps/Booking/Feature/BookingRetentionTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Retention of JS Rezervace (GDPR storage limitation, zadání R10): reservations whose
 *   end is older than the period are anonymised (personal values erased, the row kept for the
 *   numbers), once; the IP hashes of the reservations that are over are cleared every run; the log
 *   goes with the core `audit_logs`; the period is a row of Core → Právní dokumenty (365 days by
 *   default) and the core purge runs it; an anonymised reservation cannot be corrected.
 * @dependencies BookingFixtures, BookingRetentionSource, RetentionPurgeService, RealtimeFake.
 */

namespace Tests\Apps\Booking\Feature;

use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Services\BookingRetentionSource;
use App\Apps\Booking\Support\BookingSignals;
use App\Models\Core\CoreRetentionSetting;
use App\Models\RefreshToken;
use App\Services\Retention\RetentionPurgeService;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Tests\Apps\Booking\Support\BookingFixtures;
use Tests\TestCase;

class BookingRetentionTest extends TestCase
{
    use BookingFixtures;

    /** @var \App\Apps\Booking\Models\BookingEvent|null Event of the reservations of a test. */
    private ?\App\Apps\Booking\Models\BookingEvent $retentionEvent = null;

    /** @description Friday 4 December 2026 08:00 in Prague. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->atLocal('2026-12-04 08:00');
    }

    /** @description Clears the fixed moment. */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @description A reservation with every personal value and the hashes filled in.
     * @param string $localStart "Y-m-d H:i".
     * @param array<string, mixed> $attributes Over the defaults.
     * @return BookingReservation
     */
    private function full(string $localStart, array $attributes = []): BookingReservation
    {
        $this->retentionEvent ??= $this->event(['name' => 'Konzultace', 'slug' => 'konzultace-retence']);
        $reservation = $this->reserve($this->retentionEvent, $localStart, 60, array_merge([
            'phone' => '+420 777 123 456', 'note' => 'Parkování', 'admin_note' => 'VIP', 'cancel_reason' => null,
        ], $attributes));
        $reservation->forceFill(['cancel_token_hash' => hash('sha256', 'x' . $reservation->id), 'ip_hash' => hash('sha256', 'ip' . $reservation->id)])->save();

        return $reservation;
    }

    /**
     * @description The source: the kind of the reservations with 365 days, the log of the
     *   application for the core, an unknown key refused.
     * @input BookingRetentionSource.
     * @output ['booking_reservations' => 365]; [BookingLog]; InvalidArgumentException.
     */
    public function test_source(): void
    {
        $source = new BookingRetentionSource();
        $this->assertSame(['booking_reservations' => 365], $source->defaults());
        $this->assertSame([BookingLog::class], $source->auditLogModels());
        $this->expectException(InvalidArgumentException::class);
        $source->purge('booking_other', Carbon::now());
    }

    /**
     * @description Anonymisation: reservations ended before the cut-off (also a cancelled one) lose
     *   their personal values and hashes and get anonymized_at; younger ones are untouched; the
     *   second run finds nothing; the open lists are told.
     * @input Ended 400 days ago (confirmed), 400 days ago (cancelled with a reason), 100 days ago;
     *   purge with now − 365 days twice; a session with the tab of the application.
     * @output 2, then 0; names / e-mails '', the rest null, event, time, persons and state kept;
     *   the young one unchanged; booking.reservations.changed sent.
     */
    public function test_anonymises_the_reservations_after_the_period(): void
    {
        RefreshToken::create(['user_id' => $this->userWith(['view-booking'])->id, 'token' => 'a', 'family' => 'bk', 'expires_at' => now()->addDay()]);
        $old = $this->full('2025-10-30 09:00', ['persons' => 2]);
        $cancelled = $this->full('2025-10-29 09:00', ['status' => BookingReservation::STATUS_CANCELLED_ADMIN, 'cancel_reason' => 'Nemoc']);
        $young = $this->full('2026-08-26 09:00');
        $this->realtime->reset();

        $source = new BookingRetentionSource();
        $this->assertSame(2, $source->purge('booking_reservations', Carbon::now()->subDays(365)));
        $this->assertCount(1, $this->realtime->sent(BookingSignals::RESERVATIONS));
        $this->realtime->reset();
        $this->assertSame(0, $source->purge('booking_reservations', Carbon::now()->subDays(365)));
        $this->assertSame([], $this->realtime->sent(BookingSignals::RESERVATIONS));

        foreach ([$old, $cancelled] as $reservation) {
            $row = BookingReservation::find($reservation->id);
            $this->assertSame(['', '', null, null, null, null, null, null], [$row->name, $row->email, $row->phone, $row->note, $row->admin_note,
                $row->cancel_reason, $row->cancel_token_hash, $row->ip_hash]);
            $this->assertTrue($row->isAnonymized());
            $this->assertSame($reservation->starts_at->toIso8601String(), $row->starts_at->toIso8601String());
        }
        $this->assertSame([2, 'cancelled_admin'], [BookingReservation::find($old->id)->persons, BookingReservation::find($cancelled->id)->status]);
        $fresh = BookingReservation::find($young->id);
        $this->assertSame(['Jana Nováková', 'jana@example.com', '+420 777 123 456'], [$fresh->name, $fresh->email, $fresh->phone]);
        $this->assertFalse($fresh->isAnonymized());
    }

    /**
     * @description The clean-up of every run clears the IP hashes of the reservations that are
     *   over and keeps the ones of the coming reservations (the limit per IP).
     * @input A reservation of yesterday and one of next week, both with an IP hash.
     * @output ['booking_ip_hashes' => 1]; yesterday's hash null, next week's kept.
     */
    public function test_clears_the_ip_hashes_of_ended_reservations(): void
    {
        $past = $this->full('2026-12-03 09:00');
        $coming = $this->full('2026-12-10 09:00');

        $this->assertSame(['booking_ip_hashes' => 1], (new BookingRetentionSource())->cleanUp());
        $this->assertNull(BookingReservation::find($past->id)->ip_hash);
        $this->assertNotNull(BookingReservation::find($coming->id)->ip_hash);
    }

    /**
     * @description The core runs it: the row of the reservations with 365 days exists, the purge
     *   anonymises and counts, the clean-up count is in the result; switched off keeps everything.
     * @input A reservation ended 400 days ago; purgeAll(); a second old one with the period off.
     * @output Row booking_reservations 365; result booking_reservations 1 and booking_ip_hashes;
     *   last_deleted_count 1; then null and the reservation kept.
     */
    public function test_the_core_purge_runs_it(): void
    {
        $this->full('2025-10-30 09:00');
        $service = app(RetentionPurgeService::class);

        $result = $service->purgeAll();
        $this->assertSame(365, CoreRetentionSetting::where('data_key', 'booking_reservations')->value('retention_days'));
        $this->assertSame(1, $result['booking_reservations']);
        $this->assertArrayHasKey('booking_ip_hashes', $result);
        $this->assertSame(1, CoreRetentionSetting::where('data_key', 'booking_reservations')->value('last_deleted_count'));

        CoreRetentionSetting::where('data_key', 'booking_reservations')->update(['retention_days' => null]);
        $kept = $this->full('2025-10-28 09:00');
        $this->assertNull($service->purgeAll()['booking_reservations']);
        $this->assertFalse(BookingReservation::find($kept->id)->isAnonymized());
    }

    /**
     * @description An anonymised reservation in the administration: the time of the anonymisation
     *   in the answer, no correction (409 BOOKING_ANONYMIZED).
     * @input Anonymised reservation; GET and PUT as a manager.
     * @output anonymized_at set, name ''; 409 with the code; nothing changed.
     */
    public function test_anonymised_reservation_cannot_be_corrected(): void
    {
        $reservation = $this->full('2025-10-30 09:00');
        (new BookingRetentionSource())->purge('booking_reservations', Carbon::now()->subDays(365));
        $this->signIn($this->userWith(['view-booking', 'booking-reservations-view', 'booking-reservations-manage']));

        $this->getJson("/api/booking/reservations/{$reservation->id}")->assertOk()
            ->assertJsonPath('data.name', '')->assertJsonPath('data.anonymized_at', fn ($value) => is_string($value) && $value !== '');
        $this->putJson("/api/booking/reservations/{$reservation->id}", ['name' => 'Jana'])->assertStatus(409)
            ->assertJsonPath('error_code', 'BOOKING_ANONYMIZED');
        $this->assertSame('', BookingReservation::find($reservation->id)->name);
    }
}
