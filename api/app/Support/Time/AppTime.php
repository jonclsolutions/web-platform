<?php
/**
 * @file AppTime.php
 * @path app/Support/Time/AppTime.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Times of the application (issue #86): the database and the application work in
 *   UTC, people see their own zone. One place for the four conversions:
 *   - api()      a time for an answer of the API - ISO 8601 with its offset ("…T20:15:00+00:00"),
 *                so every browser shows it in its own zone (never "Y-m-d H:i:s" without a zone);
 *   - display()  a time for people outside the browser (e-mails, texts of the server) in the zone of
 *                the installation (APP_TIMEZONE, config app.display_timezone);
 *   - parse()    a time sent by a form: with an offset as it is, without one ("2026-12-31",
 *                "2026-12-31 10:00") in the zone of the person (header X-Timezone of the admin,
 *                else the zone of the installation);
 *   - dayRange() a day "2026-12-03" in the zone of the person as the UTC range [from, to) - the
 *                filters by day (instead of whereDate(), which takes the day of UTC).
 * @note The zone of the browser comes in the header X-Timezone (an IANA name, TimezoneInterceptor);
 *   an old name some browsers still report (Asia/Calcutta, Europe/Kiev …) is mapped to its current
 *   one (ALIASES); an unknown name falls back to the offset of the browser (X-Timezone-Offset,
 *   minutes east of UTC - a fixed offset without summer time), then to the installation
 *   (audit 2026-12-03 U3).
 * @note api() writes the same form as the Eloquent serialization of a model
 *   ("2026-12-03T20:15:00.000000Z") - one form of a time in every answer (audit U15).
 * @dependencies Illuminate\Support\Carbon, config app.display_timezone.
 */

namespace App\Support\Time;

use DateTimeInterface;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class AppTime
{
    /** @description Header with the IANA zone of the browser (e.g. "Europe/Prague"). */
    public const ZONE_HEADER = 'X-Timezone';

    /** @description Header with the offset of the browser in minutes east of UTC (Prague in winter 60). */
    public const OFFSET_HEADER = 'X-Timezone-Offset';

    /** @description Format of a time in the answers of the API (as Carbon::toJSON(), always UTC). */
    public const API_FORMAT = 'Y-m-d\\TH:i:s.u\\Z';

    /**
     * @description Old names of zones some browsers report (ICU) → the current IANA names (PHP lists
     *   only those). A name not here and not known to PHP falls back to the offset.
     */
    public const ALIASES = [
        'Asia/Calcutta' => 'Asia/Kolkata', 'Asia/Saigon' => 'Asia/Ho_Chi_Minh', 'Asia/Katmandu' => 'Asia/Kathmandu',
        'Asia/Rangoon' => 'Asia/Yangon', 'Asia/Dacca' => 'Asia/Dhaka', 'Asia/Thimbu' => 'Asia/Thimphu',
        'Asia/Ulan_Bator' => 'Asia/Ulaanbaatar', 'Asia/Macao' => 'Asia/Macau', 'Asia/Chongqing' => 'Asia/Shanghai',
        'Asia/Harbin' => 'Asia/Shanghai', 'Asia/Ujung_Pandang' => 'Asia/Makassar', 'Asia/Ashkhabad' => 'Asia/Ashgabat',
        'Europe/Kiev' => 'Europe/Kyiv', 'Europe/Uzhgorod' => 'Europe/Kyiv', 'Europe/Zaporozhye' => 'Europe/Kyiv',
        'Europe/Nicosia' => 'Asia/Nicosia', 'Atlantic/Faeroe' => 'Atlantic/Faroe',
        'America/Buenos_Aires' => 'America/Argentina/Buenos_Aires', 'America/Catamarca' => 'America/Argentina/Catamarca',
        'America/Cordoba' => 'America/Argentina/Cordoba', 'America/Jujuy' => 'America/Argentina/Jujuy',
        'America/Mendoza' => 'America/Argentina/Mendoza', 'America/Indianapolis' => 'America/Indiana/Indianapolis',
        'America/Louisville' => 'America/Kentucky/Louisville', 'America/Godthab' => 'America/Nuuk',
        'America/Montreal' => 'America/Toronto', 'America/Shiprock' => 'America/Denver',
        'Africa/Asmera' => 'Africa/Asmara', 'Africa/Timbuktu' => 'Africa/Bamako',
        'Pacific/Truk' => 'Pacific/Chuuk', 'Pacific/Ponape' => 'Pacific/Pohnpei', 'Pacific/Enderbury' => 'Pacific/Kanton',
        'Pacific/Samoa' => 'Pacific/Pago_Pago', 'Australia/ACT' => 'Australia/Sydney', 'Australia/Canberra' => 'Australia/Sydney',
        'Etc/UTC' => 'UTC', 'Etc/GMT' => 'UTC', 'GMT' => 'UTC', 'Etc/Universal' => 'UTC', 'Etc/Zulu' => 'UTC',
    ];
    /** @description Format of the times for people (e-mails): "3. 12. 2026 21:15". */
    public const DISPLAY_FORMAT = 'j. n. Y H:i';

    /**
     * @description Whether a text is a time zone PHP knows (an IANA name or "UTC").
     * @param mixed $zone Candidate.
     * @return bool
     */
    public static function isZone(mixed $zone): bool
    {
        if (!is_string($zone) || $zone === '' || strlen($zone) > 64) {
            return false;
        }

        return in_array($zone, DateTimeZone::listIdentifiers(), true);
    }

    /**
     * @description A zone of a browser as a name PHP knows: as it is, or its current name for an old
     *   one (ALIASES); null when unknown.
     * @param mixed $zone Name from the header.
     * @return string|null
     */
    public static function knownZone(mixed $zone): ?string
    {
        if (self::isZone($zone)) {
            return $zone;
        }
        $current = is_string($zone) ? (self::ALIASES[$zone] ?? null) : null;

        return $current !== null && self::isZone($current) ? $current : null;
    }

    /**
     * @description The offset of the browser (minutes east of UTC) as a zone "+01:00"; null when
     *   missing or out of the world's range (-12 h … +14 h).
     * @param mixed $minutes Header value.
     * @return string|null
     */
    public static function offsetZone(mixed $minutes): ?string
    {
        if (!is_string($minutes) || preg_match('/^[+-]?\d{1,3}$/D', $minutes) !== 1 || abs((int) $minutes) > 840 || (int) $minutes < -720) {
            return null;
        }
        $value = (int) $minutes;

        return sprintf('%s%02d:%02d', $value < 0 ? '-' : '+', intdiv(abs($value), 60), abs($value) % 60);
    }

    /**
     * @description Zone of the installation (APP_TIMEZONE); UTC when it is not a known zone.
     * @return string
     */
    public static function displayZone(): string
    {
        $zone = config('app.display_timezone');

        return self::isZone($zone) ? $zone : 'UTC';
    }

    /**
     * @description Zone of the person of the request: the header X-Timezone of the browser (an old
     *   name mapped), else its offset (X-Timezone-Offset), else the zone of the installation (a
     *   request of the system - a job, a command).
     * @param Request|null $request The request (the current one when null).
     * @return string
     */
    public static function zone(?Request $request = null): string
    {
        $request ??= app()->bound('request') ? app('request') : null;

        return self::knownZone($request?->header(self::ZONE_HEADER))
            ?? self::offsetZone($request?->header(self::OFFSET_HEADER))
            ?? self::displayZone();
    }

    /**
     * @description A time for an answer of the API: ISO 8601 in UTC - the form of a serialized model.
     * @param DateTimeInterface|string|null $value A time (a text without a zone is UTC - as stored).
     * @return string|null "2026-12-03T20:15:00.000000Z"; null for an empty value.
     */
    public static function api(DateTimeInterface|string|null $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $time = $value instanceof DateTimeInterface ? Carbon::instance($value) : Carbon::parse($value, 'UTC');

        return $time->copy()->utc()->format(self::API_FORMAT);
    }

    /**
     * @description A time for people outside the browser (e-mails) in the zone of the installation,
     *   or in the given zone (a name of a file made for the person - zone()).
     * @param DateTimeInterface|string|null $value A time (a text without a zone is UTC).
     * @param string $format PHP date format (`T` adds the abbreviation of the zone, "CET").
     * @param string|null $zone Zone (default: the installation).
     * @return string|null Formatted time; null for an empty value.
     */
    public static function display(DateTimeInterface|string|null $value, string $format = self::DISPLAY_FORMAT, ?string $zone = null): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $time = $value instanceof DateTimeInterface ? Carbon::instance($value) : Carbon::parse($value, 'UTC');

        return $time->copy()->setTimezone($zone ?? self::displayZone())->format($format);
    }

    /**
     * @description A time sent by a form as a UTC Carbon: with an offset as it is, without one in
     *   the zone of the person (X-Timezone, else the installation).
     * @param DateTimeInterface|string|null $value Input ("2026-12-31", "2026-12-31 10:00", ISO with offset).
     * @param string|null $zone Zone of a value without an offset (default: zone()).
     * @return Carbon|null UTC time; null for an empty value.
     */
    public static function parse(DateTimeInterface|string|null $value, ?string $zone = null): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->copy()->utc();
        }

        return Carbon::parse($value, $zone ?? self::zone())->utc();
    }

    /**
     * @description Today of the person ("Y-m-d" in the zone - overdue deadlines, the day of a calendar).
     * @param string|null $zone Zone (default: zone()).
     * @return string
     */
    public static function today(?string $zone = null): string
    {
        return Carbon::now($zone ?? self::zone())->toDateString();
    }

    /**
     * @description Condition of a day of the person on a column of moments (UTC) - the replacement of
     *   whereDate(), which takes the day of UTC: `=` the range of the day, `>=` from its start,
     *   `<=` before the start of the next day.
     * @param \Illuminate\Contracts\Database\Query\Builder $query Query.
     * @param string $column Column of moments.
     * @param mixed $day Day "Y-m-d" (from the request).
     * @param string $op `=`, `>=` or `<=`.
     * @param string|null $field Name of the request parameter (the key of the error; default the column).
     * @return void
     * @throws ValidationException 422 for a value that is no day "Y-m-d" (audit U13).
     */
    public static function whereDay($query, string $column, mixed $day, string $op = '=', ?string $field = null): void
    {
        if (!self::isDay($day)) {
            throw ValidationException::withMessages([$field ?? $column => ['The day must be a date in the form YYYY-MM-DD.']]);
        }
        [$from, $to] = self::dayRange($day);
        match ($op) {
            '>=' => $query->where($column, '>=', $from),
            '<=' => $query->where($column, '<', $to),
            default => $query->where($column, '>=', $from)->where($column, '<', $to),
        };
    }

    /**
     * @description Whether a value is an existing day "Y-m-d".
     * @param mixed $day Value.
     * @return bool
     */
    public static function isDay(mixed $day): bool
    {
        return is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) === 1
            && checkdate((int) substr($day, 5, 2), (int) substr($day, 8, 2), (int) substr($day, 0, 4));
    }

    /**
     * @description A day of the installation (rules of the business - the validity of a coupon):
     *   "2026-12-31" → 00:00 (start) or 23:59:59 (end) of that day in the zone of the installation,
     *   as UTC; any other value as parse() does it in the zone of the installation (audit U4, U5).
     * @param DateTimeInterface|string|null $value Day or time.
     * @param bool $end The end of the day (inclusive).
     * @return Carbon|null UTC time; null for an empty value.
     */
    public static function installationDay(DateTimeInterface|string|null $value, bool $end = false): ?Carbon
    {
        if (is_string($value) && self::isDay($value)) {
            $day = Carbon::createFromFormat('!Y-m-d', $value, self::displayZone());

            return ($end ? $day->endOfDay()->startOfSecond() : $day)->utc();
        }

        return self::parse($value, self::displayZone());
    }

    /**
     * @description A day of the person as the UTC range [from, to) - 00:00 of that day up to 00:00
     *   of the next one in the zone (23 or 25 hours at a change of the summer time).
     * @param string $day "Y-m-d".
     * @param string|null $zone Zone of the day (default: zone()).
     * @return array{0: Carbon, 1: Carbon} [from, to) in UTC.
     */
    public static function dayRange(string $day, ?string $zone = null): array
    {
        $start = Carbon::createFromFormat('!Y-m-d', substr($day, 0, 10), $zone ?? self::zone());

        return [$start->copy()->utc(), $start->copy()->addDay()->utc()];
    }
}
