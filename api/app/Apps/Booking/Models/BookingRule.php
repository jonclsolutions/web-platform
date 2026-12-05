<?php
/**
 * @file BookingRule.php
 * @path app/Apps/Booking/Models/BookingRule.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One weekly rule of a reservation event (booking_rules): in the mode `slots` one
 *   slot (weekday, start, length), in the mode `duration` one interval of the opening hours
 *   (weekday, from, to). Times "HH:MM" in the zone of the installation.
 * @dependencies BookingEvent.
 */

namespace App\Apps\Booking\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $event_id
 * @property int $weekday 1 = Monday … 7 = Sunday (ISO 8601).
 * @property string $start_time "HH:MM".
 * @property string|null $end_time "HH:MM" - end of the interval (mode duration).
 * @property int|null $duration_minutes Length of the slot (mode slots).
 */
class BookingRule extends Model
{
    protected $table = 'booking_rules';

    public $timestamps = false;

    protected $fillable = ['weekday', 'start_time', 'end_time', 'duration_minutes'];

    protected $casts = ['weekday' => 'integer', 'duration_minutes' => 'integer'];

    /**
     * @description The event of the rule.
     * @return BelongsTo<BookingEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(BookingEvent::class, 'event_id');
    }
}
