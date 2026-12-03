<?php
/**
 * @file CoreSecurityEventHit.php
 * @path app/Models/Core/CoreSecurityEventHit.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One distinct request behind an aggregated security event (issue #84): method,
 *   path, names of the query parameters and what was found in it (`note`), with the number of
 *   repeats. Written only by CoreSecurityEvent::record() (query builder, atomic), read by the admin.
 * @note No values of the query, no body (GDPR data minimization). Deleted with its event.
 * @dependencies CoreSecurityEvent (table core_security_event_hits).
 */

namespace App\Models\Core;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CoreSecurityEventHit extends Model
{
    protected $table = 'core_security_event_hits';

    /** @description Own time columns (first_at / last_at), no created_at / updated_at. */
    public $timestamps = false;

    /** @description Written only by CoreSecurityEvent::record() through the query builder. */
    protected $guarded = ['*'];

    protected $casts = [
        'hits'     => 'integer',
        'first_at' => 'datetime',
        'last_at'  => 'datetime',
    ];

    /** @description The aggregated event of the request. */
    public function event(): BelongsTo
    {
        return $this->belongsTo(CoreSecurityEvent::class, 'event_id');
    }
}
