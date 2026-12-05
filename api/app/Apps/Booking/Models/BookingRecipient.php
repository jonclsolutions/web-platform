<?php
/**
 * @file BookingRecipient.php
 * @path app/Apps/Booking/Models/BookingRecipient.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description An account that wants an e-mail about every new reservation (booking_recipients) -
 *   each user switches it on for himself, off by default; removed with the account (foreign key).
 * @dependencies User.
 */

namespace App\Apps\Booking\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 */
class BookingRecipient extends Model
{
    protected $table = 'booking_recipients';

    protected $fillable = ['user_id'];

    /**
     * @description The account.
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
