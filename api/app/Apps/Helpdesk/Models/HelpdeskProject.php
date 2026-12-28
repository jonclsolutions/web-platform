<?php
/**
 * @file HelpdeskProject.php
 * @path app/Apps/Helpdesk/Models/HelpdeskProject.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A project of a client in the Helpdesk: what is reported about (a website, an
 *   administration, an app …), the people who may report and the two ways to prove they come from
 *   the client - the support code (typed on /helpdesk, also when the client's website is down) and
 *   the key of the button in the client's administration. Reports belong to the project by its id,
 *   so the code and the key can change at any time.
 * @security The code and the key are encrypted (APP_KEY); the code is found by its HMAC. Neither is
 *   ever in a log or in the history of the record.
 * @dependencies HelpdeskContact, HasAuthorship, HasHistory.
 */

namespace App\Apps\Helpdesk\Models;

use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int         $id
 * @property string      $public_id                hdp_ + 24 hex, never changes
 * @property string      $name
 * @property string      $client
 * @property string      $type                     TYPES
 * @property string|null $domain
 * @property string      $support_code             e.g. JS-7K4M-92QX
 * @property string      $support_code_hash
 * @property Carbon|null $support_code_changed_at
 * @property string|null $secret                   64 hex; null = without the button
 * @property Carbon|null $secret_changed_at
 * @property Carbon|null $secret_used_at
 * @property string|null $note                     Internal, the client never sees it
 * @property bool        $is_closed                Takes no new reports (its history stays)
 * @property Carbon|null $closed_at
 */
class HelpdeskProject extends Model
{
    use HasAuthorship, HasHistory;

    /** @description Kinds of the solution. */
    public const TYPES = ['web', 'admin', 'mobile', 'desktop', 'other'];

    /** @description Prefix of the permanent id. */
    public const PUBLIC_ID_PREFIX = 'hdp_';

    /** @description The key as the client pastes it: the permanent id and the secret in one line. */
    public const KEY_PATTERN = '/^(hdp_[0-9a-f]{24})_([0-9a-f]{64})$/';

    /** @description Characters of the support code (no 0 / O, 1 / I / L - read out over the phone). */
    private const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    /** @description Attributes the application changes by itself - no author / history change. */
    public const UNTRACKED_ATTRIBUTES = ['support_code_hash', 'support_code_changed_at', 'secret_changed_at', 'secret_used_at', 'closed_at'];

    protected $table = 'helpdesk_projects';

    protected $fillable = ['name', 'client', 'type', 'domain', 'note'];

    protected $hidden = ['support_code', 'support_code_hash', 'secret'];

    protected $casts = [
        'support_code' => 'encrypted',
        'support_code_changed_at' => 'datetime',
        'secret' => 'encrypted',
        'secret_changed_at' => 'datetime',
        'secret_used_at' => 'datetime',
        'is_closed' => 'boolean',
        'closed_at' => 'datetime',
    ];

    /** @description A new project gets its permanent id and its support code. */
    protected static function booted(): void
    {
        static::creating(function (self $project) {
            $project->public_id = self::newPublicId();
            $project->renewSupportCode();
        });
    }

    /** @return HasMany<HelpdeskContact> */
    public function contacts(): HasMany
    {
        return $this->hasMany(HelpdeskContact::class, 'project_id')->orderBy('name')->orderBy('id');
    }

    /** @return HasMany<HelpdeskTicket> */
    public function tickets(): HasMany
    {
        return $this->hasMany(HelpdeskTicket::class, 'project_id');
    }

    /**
     * @description Sets a new support code (the old one stops working); not saved.
     * @return void
     */
    public function renewSupportCode(): void
    {
        do {
            $characters = '';
            for ($i = 0; $i < 8; $i++) {
                $characters .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
            $code = 'JS-' . substr($characters, 0, 4) . '-' . substr($characters, 4);
            $hash = self::codeHash($code);
        } while (self::query()->where('support_code_hash', $hash)->exists());
        $this->support_code = $code;
        $this->support_code_hash = $hash;
        $this->support_code_changed_at = now();
    }

    /**
     * @description Sets a new key of the button (the old one stops working); not saved.
     * @return string The key to paste into the client's administration - shown once.
     */
    public function renewKey(): string
    {
        $this->secret = bin2hex(random_bytes(32));
        $this->secret_changed_at = now();
        $this->secret_used_at = null;

        return "{$this->public_id}_{$this->secret}";
    }

    /**
     * @description The open project of a typed support code (case, spaces and dashes do not matter).
     * @param string $code What the visitor typed.
     * @return self|null
     */
    public static function ofSupportCode(string $code): ?self
    {
        return self::query()->where('support_code_hash', self::codeHash($code))->where('is_closed', false)->first();
    }

    /**
     * @description The lookup value of a support code. Keyed: the short code could be guessed from a
     *   plain hash of a leaked database.
     * @param string $code Code in any spelling.
     * @return string 64 hex
     */
    public static function codeHash(string $code): string
    {
        $characters = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($code));
        // the prefix may be left out (JS is a part of the alphabet - only a code of 10 has it)
        if (strlen($characters) === 10 && str_starts_with($characters, 'JS')) {
            $characters = substr($characters, 2);
        }

        return hash_hmac('sha256', "helpdesk-code:{$characters}", (string) config('app.key'));
    }

    /** @description A new permanent id not used by another project. */
    private static function newPublicId(): string
    {
        do {
            $id = self::PUBLIC_ID_PREFIX . bin2hex(random_bytes(12));
        } while (self::query()->where('public_id', $id)->exists());

        return $id;
    }
}
