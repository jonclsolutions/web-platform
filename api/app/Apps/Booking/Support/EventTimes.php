<?php
/**
 * @file EventTimes.php
 * @path app/Apps/Booking/Support/EventTimes.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The times of a reservation event in the history of the event (audit 2026-12-04
 *   B6): the weekly rules and the exceptions are rows of their own tables, so their changes are
 *   written as one field each (`rules`, `exceptions`) with the readable lists before and after -
 *   "Mon 09:00–10:00", "2026-12-24 closed", "2026-12-31 10:00–12:00". Also closing one day of an
 *   event (the dialog "Cancel a day").
 * @dependencies BookingEvent, BookingException, RecordHistory (noteRelation).
 */

namespace App\Apps\Booking\Support;

use App\Apps\Booking\Models\BookingEvent;
use App\Support\History\RecordHistory;

final class EventTimes
{
    /** @description Short names of the days (ISO 1 = Monday) - the history is language-neutral data. */
    private const DAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    /**
     * @description One time as text: a slot "09:00–10:00" (start + length), opening hours
     *   "09:00–17:00" - by the shape of the time (old times of another mode read right too).
     * @param array<string, mixed> $rule start_time, end_time / duration_minutes.
     * @return string
     */
    public static function timeLabel(array $rule): string
    {
        $start = (string) ($rule['start_time'] ?? '');
        if (!empty($rule['duration_minutes'])) {
            [$hours, $minutes] = array_map('intval', explode(':', $start) + [0, 0]);
            // a slot over midnight ends on the next day: 23:00 + 2 h = "23:00–01:00"
            $end = ($hours * 60 + $minutes + (int) ($rule['duration_minutes'] ?? 0)) % 1440;

            return sprintf('%s–%02d:%02d', $start, intdiv($end, 60), $end % 60);
        }

        return $start . '–' . (string) ($rule['end_time'] ?? '');
    }

    /**
     * @description The weekly rules as texts ("Mon 09:00–10:00").
     * @param iterable<array<string, mixed>> $rules Rules with `weekday`.
     * @return array<int, string>
     */
    public static function ruleLabels(iterable $rules): array
    {
        $labels = [];
        foreach ($rules as $rule) {
            $labels[] = (self::DAYS[(int) ($rule['weekday'] ?? 0)] ?? '?') . ' ' . self::timeLabel((array) $rule);
        }

        return $labels;
    }

    /**
     * @description The exceptions as texts ("2026-12-24 closed", "2026-12-31 10:00–12:00, 13:00–14:00").
     * @param iterable<array<string, mixed>> $exceptions Exceptions (date, closed, rules).
     * @return array<int, string>
     */
    public static function exceptionLabels(iterable $exceptions): array
    {
        $labels = [];
        foreach ($exceptions as $exception) {
            $times = array_map(fn ($rule) => self::timeLabel((array) $rule), (array) ($exception['rules'] ?? []));
            $labels[] = $exception['date'] . ' ' . (!empty($exception['closed']) || $times === [] ? 'closed' : implode(', ', $times));
        }

        return $labels;
    }

    /**
     * @description Writes a change of the times into the history of the event.
     * @param BookingEvent $event The event.
     * @param string $field `rules` | `exceptions`.
     * @param array<int, string> $old Texts before.
     * @param array<int, string> $new Texts after.
     * @return void
     */
    public static function noteChange(BookingEvent $event, string $field, array $old, array $new): void
    {
        RecordHistory::noteRelation($event, $field, $old, $new);
    }

    /**
     * @description Closes one day of an event (an exception "closed" - an existing exception of the
     *   day becomes closed, its note stays unless a new one is given); written to the history.
     * @param BookingEvent $event The event.
     * @param string $date Day "Y-m-d".
     * @param string|null $note Note of the exception (e.g. the reason).
     * @return bool The day was not closed before.
     */
    public static function closeDay(BookingEvent $event, string $date, ?string $note): bool
    {
        $before = self::currentExceptions($event);
        $exception = $event->exceptions()->whereDate('date', $date)->first();
        if ($exception !== null && $exception->closed) {
            return false;
        }
        $note = $note !== null ? mb_substr(trim($note), 0, 160) : null;
        if ($exception !== null) {
            $exception->forceFill(['closed' => true, 'rules' => null, 'note' => $note ?: $exception->note])->save();
        } else {
            $event->exceptions()->create(['date' => $date, 'closed' => true, 'rules' => null, 'note' => $note ?: null]);
        }
        self::noteChange($event, 'exceptions', $before, self::currentExceptions($event));

        return true;
    }

    /**
     * @description The stored exceptions of an event as texts.
     * @param BookingEvent $event The event.
     * @return array<int, string>
     */
    public static function currentExceptions(BookingEvent $event): array
    {
        return self::exceptionLabels($event->exceptions()->orderBy('date')->get()->map(fn ($e) => [
            'date' => $e->date->format('Y-m-d'), 'closed' => $e->closed, 'rules' => $e->rules,
        ]));
    }
}
