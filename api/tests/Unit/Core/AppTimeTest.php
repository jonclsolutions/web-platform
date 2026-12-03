<?php

/**
 * @file AppTimeTest.php
 * @path api/tests/Unit/Core/AppTimeTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description AppTime (issue #86): the zone of the person (header X-Timezone, else the
 *   installation), times for the API (ISO UTC with the offset), for people (the zone of the
 *   installation), times of forms and days as UTC ranges - summer and winter time.
 * @dependencies Tests\TestCase, App\Support\Time\AppTime.
 */

namespace Tests\Unit\Core;

use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * @description The conversions of AppTime.
 */
class AppTimeTest extends TestCase
{
    /**
     * @description The zone of the person: a known header, else the installation; an unknown zone
     *   of the installation is UTC.
     * @input headers Europe/London, 'Mars/Base', none, 70 characters; display_timezone 'Nowhere'.
     * @output Europe/London; Europe/Prague ×3; UTC.
     */
    public function test_the_zone_of_the_person(): void
    {
        $request = fn (?string $zone) => tap(Request::create('/x'), fn (Request $r) => $zone === null ? null : $r->headers->set('X-Timezone', $zone));
        $this->assertSame('Europe/London', AppTime::zone($request('Europe/London')));
        $this->assertSame('Europe/Prague', AppTime::zone($request('Mars/Base')));
        $this->assertSame('Europe/Prague', AppTime::zone($request(null)));
        $this->assertSame('Europe/Prague', AppTime::zone($request(str_repeat('A', 70))));
        $this->assertSame('Europe/Prague', AppTime::zone());
        $this->assertFalse(AppTime::isZone(5));

        config(['app.display_timezone' => 'Nowhere']);
        $this->assertSame('UTC', AppTime::displayZone());
    }

    /**
     * @description A time for the API is UTC with the offset; a time for people is in the zone of
     *   the installation; empty values stay empty.
     * @input A Prague Carbon 2026-07-01 12:00; a stored text '2026-12-01 23:14:00'; null; ''.
     * @output '2026-07-01T10:00:00.000000Z', '2026-12-01T23:14:00.000000Z' (the form of a
     *   serialized model, audit U15); display '2. 12. 2026 00:14'
     *   and 'H:i' 12:00; null ×4.
     */
    public function test_api_and_display(): void
    {
        $this->assertSame('2026-07-01T10:00:00.000000Z', AppTime::api(Carbon::parse('2026-07-01 12:00', 'Europe/Prague')));
        $this->assertSame('2026-12-01T23:14:00.000000Z', AppTime::api('2026-12-01 23:14:00'));
        $this->assertSame('2. 12. 2026 00:14', AppTime::display('2026-12-01 23:14:00'));
        $this->assertSame('12:00', AppTime::display(Carbon::parse('2026-07-01 10:00', 'UTC'), 'H:i'));
        $this->assertNull(AppTime::api(null));
        $this->assertNull(AppTime::api(''));
        $this->assertNull(AppTime::display(null));
        $this->assertNull(AppTime::display(''));
    }

    /**
     * @description A time of a form: with an offset as it is, without one in the given zone /
     *   the zone of the person; a DateTime becomes UTC; empty is null.
     * @input '2026-12-01' (Prague); '2026-12-01 10:00' New York; '2026-12-01T10:00:00+02:00';
     *   a Prague DateTime; null; ''.
     * @output 2026-11-30 23:00 UTC; 15:00 UTC; 08:00 UTC; 11:00 UTC; null ×2.
     */
    public function test_parse(): void
    {
        $this->assertSame('2026-11-30 23:00:00', AppTime::parse('2026-12-01')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-01 15:00:00', AppTime::parse('2026-12-01 10:00', 'America/New_York')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-01 08:00:00', AppTime::parse('2026-12-01T10:00:00+02:00')->format('Y-m-d H:i:s'));
        $parsed = AppTime::parse(new \DateTimeImmutable('2026-12-01 12:00', new \DateTimeZone('Europe/Prague')));
        $this->assertSame(['2026-12-01 11:00:00', 'UTC'], [$parsed->format('Y-m-d H:i:s'), $parsed->getTimezone()->getName()]);
        $this->assertNull(AppTime::parse(null));
        $this->assertNull(AppTime::parse(''));
    }

    /**
     * @description A day as the UTC range of the person: winter, summer, the day of the change to
     *   summer time (23 hours); today of a zone.
     * @input 2026-12-03, 2026-07-01, 2026-03-29 in Prague; 2026-12-03 in New York; now 2026-12-02
     *   23:30 UTC.
     * @output [12-02 23:00, 12-03 23:00); [06-30 22:00, 07-01 22:00); [03-28 23:00, 03-29 22:00);
     *   [12-03 05:00, 12-04 05:00); today Prague 2026-12-03, New York 2026-12-02.
     */
    public function test_day_range_and_today(): void
    {
        $range = fn (string $day, ?string $zone = null) => array_map(fn (Carbon $c) => $c->format('Y-m-d H:i'), AppTime::dayRange($day, $zone));
        $this->assertSame(['2026-12-02 23:00', '2026-12-03 23:00'], $range('2026-12-03'));
        $this->assertSame(['2026-06-30 22:00', '2026-07-01 22:00'], $range('2026-07-01'));
        $this->assertSame(['2026-03-28 23:00', '2026-03-29 22:00'], $range('2026-03-29'));
        $this->assertSame(['2026-12-03 05:00', '2026-12-04 05:00'], $range('2026-12-03', 'America/New_York'));

        $this->travelTo(Carbon::parse('2026-12-02 23:30:00', 'UTC'));
        $this->assertSame('2026-12-03', AppTime::today());
        $this->assertSame('2026-12-02', AppTime::today('America/New_York'));
    }

    /**
     * @description An old name of a zone some browsers report is taken by its current name; an
     *   unknown name falls back to the offset of the browser, then to the installation (U3).
     * @input X-Timezone Asia/Calcutta; Mars/Base with X-Timezone-Offset 330 / -300 / 900 / 'x' /
     *   none; offsets 0, 840, -720, -721.
     * @output Asia/Kolkata; +05:30, -05:00, Europe/Prague ×3; +00:00, +14:00, -12:00, null.
     */
    public function test_old_names_and_the_offset_of_the_browser(): void
    {
        $request = function (string $zone, ?string $offset = null) {
            $r = Request::create('/x');
            $r->headers->set('X-Timezone', $zone);
            if ($offset !== null) {
                $r->headers->set('X-Timezone-Offset', $offset);
            }

            return $r;
        };
        $this->assertSame('Asia/Kolkata', AppTime::zone($request('Asia/Calcutta')));
        $this->assertSame('+05:30', AppTime::zone($request('Mars/Base', '330')));
        $this->assertSame('-05:00', AppTime::zone($request('Mars/Base', '-300')));
        foreach (['900', 'x', null] as $offset) {
            $this->assertSame('Europe/Prague', AppTime::zone($request('Mars/Base', $offset)));
        }
        $this->assertSame(['+00:00', '+14:00', '-12:00', null], array_map(fn ($m) => AppTime::offsetZone($m), ['0', '840', '-720', '-721']));
        $this->assertNull(AppTime::knownZone(5));
        $this->assertSame(['2026-12-02 23:00', '2026-12-03 23:00'], array_map(fn (Carbon $c) => $c->format('Y-m-d H:i'), AppTime::dayRange('2026-12-03', '+01:00')));
    }

    /**
     * @description A day of the business is the day of the installation - its start or its whole
     *   end; a time with an offset as it is (U4, U5); display() in another zone and with the
     *   abbreviation of the zone (U7, U9).
     * @input '2026-12-31' start / end; '2026-12-31T10:00:00+02:00'; null; display in New York, 'T'.
     * @output 2026-12-30 23:00, 2026-12-31 22:59:59 UTC; 08:00 UTC; null; '2026-12-01 05:00';
     *   '2. 12. 2026 00:14 CET'.
     */
    public function test_days_of_the_installation_and_display(): void
    {
        $this->assertSame('2026-12-30 23:00:00', AppTime::installationDay('2026-12-31')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-31 22:59:59', AppTime::installationDay('2026-12-31', true)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-31 08:00:00', AppTime::installationDay('2026-12-31T10:00:00+02:00', true)->format('Y-m-d H:i:s'));
        $this->assertNull(AppTime::installationDay(null));
        $this->assertSame('2026-12-01 05:00', AppTime::display('2026-12-01 10:00:00', 'Y-m-d H:i', 'America/New_York'));
        $this->assertSame('2. 12. 2026 00:14 CET', AppTime::display('2026-12-01 23:14:00', AppTime::DISPLAY_FORMAT . ' T'));
    }

    /**
     * @description whereDay(): a value that is no day is a 422 of the field (U13); a day narrows the
     *   query to its range.
     * @input whereDay on a query with 'abc' (field date_from), '2026-02-30' (no field), '2026-12-03'.
     * @output ValidationException with key date_from; with key created_at; the SQL has two bounds.
     */
    public function test_where_day_refuses_what_is_no_day(): void
    {
        $query = \Illuminate\Support\Facades\DB::table('core_logs');
        foreach ([['abc', 'date_from'], ['2026-02-30', null]] as [$day, $field]) {
            try {
                AppTime::whereDay(clone $query, 'created_at', $day, '=', $field);
                $this->fail('no exception');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey($field ?? 'created_at', $e->errors());
            }
        }
        $narrowed = clone $query;
        AppTime::whereDay($narrowed, 'created_at', '2026-12-03');
        $this->assertSame(['2026-12-02 23:00:00', '2026-12-03 23:00:00'], array_map(fn ($b) => $b->format('Y-m-d H:i:s'), $narrowed->getBindings()));
    }
}
