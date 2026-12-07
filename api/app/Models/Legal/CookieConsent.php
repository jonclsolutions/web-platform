<?php
/**
 * @file CookieConsent.php
 * @path app/Models/Legal/CookieConsent.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One cookie consent decision of a visitor (GDPR Art. 7(1) - the controller must be
 * able to demonstrate the consent): random `consent_id` (also kept in the visitor's browser, so a
 * given decision can be found), version of the consent text, the published cookie policy it was
 * given to (`policy_version_id` = document_versions.id, VP-13), chosen categories and the time.
 * Every change of the decision is a new row - the history is the proof.
 * @security Anonymous by design: no IP address, no user agent, no account. Deleted after the
 * `cookie_consents` retention period (RetentionPurgeService).
 */

namespace App\Models\Legal;

use Illuminate\Database\Eloquent\Model;

class CookieConsent extends Model
{
    /** @var string The table keeps its original name. */
    protected $table = 'legal_cookie_consents';

    /** @description Only `created_at` - a record never changes. */
    public const UPDATED_AT = null;

    protected $fillable = [
        'consent_id',
        'version',
        'policy_version_id',
        'functional',
        'analytics',
        'marketing',
    ];

    protected $casts = [
        'version'           => 'integer',
        'policy_version_id' => 'integer',
        'functional'        => 'boolean',
        'analytics'  => 'boolean',
        'marketing'  => 'boolean',
        'created_at' => 'datetime',
    ];
}
