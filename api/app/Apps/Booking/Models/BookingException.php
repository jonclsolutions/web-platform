<?php
/**
 * @file BookingException.php
 * @path app/Apps/Booking/Models/BookingException.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description An exception of a reservation event on one date (booking_exceptions): closed that
 *   day, or other times of that day (`rules` - a list of {start_time, end_time | duration_minutes},
 *   the shape of the weekly rules without the weekday).
 * @dependencies BookingEvent.
 */

namespace App\Apps\Booking\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $event_id
 * @property \Illuminate\Support\Carbon $date The day (in the zone of the installation).
 * @property bool $closed No reservations that day.
 * @property array<int, array<string, mixed>>|null $rules Times of the day when not closed.
 * @property string|null $note Internal note (e.g. "Holiday").
 */
class BookingException extends Model
{
    protected $table = 'booking_exceptions';

    public $timestamps = false;

    protected $fillable = ['date', 'closed', 'rules', 'note'];

    protected $casts = ['date' => 'date:Y-m-d', 'closed' => 'boolean', 'rules' => 'array'];

    /**
     * @description The event of the exception.
     * @return BelongsTo<BookingEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(BookingEvent::class, 'event_id');
    }
}
