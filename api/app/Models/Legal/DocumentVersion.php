<?php
/**
 * @file DocumentVersion.php
 * @path app/Models/Legal/DocumentVersion.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A published version of a legal document in one language - the archive of what
 *   visitors were shown. The sections of the admin (DocumentSection) are the draft; "Publish a new
 *   version" freezes them here (placeholders of the company profile filled in) with the date from
 *   which the version applies. A version is never changed or deleted (except with its document
 *   type), so the wording accepted by a customer can always be shown (the e-shop order keeps its
 *   hash - TermsVersion).
 * @note `sections` = [{heading, content}, …] in the order of the document; `auto_numbering` = the
 *   public page numbers the headings (1., 2. …) - false only for the versions created from the
 *   drafts before versioning (their headings carried the numbers themselves). `hash` = SHA-256 of
 *   the published wording, `source_hash` = of the draft it was made from (draft changed since?).
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @dependencies DocumentType, User (published_by).
 */

namespace App\Models\Legal;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Concerns\HasAuthorship;

/**
 * @property int $id
 * @property int $document_type_id
 * @property string $lang
 * @property int $version Number of the version within the document type and language (1, 2 …).
 * @property \Illuminate\Support\Carbon $effective_from Day from which the version applies.
 * @property \Illuminate\Support\Carbon $published_at
 * @property int|null $published_by
 * @property bool $auto_numbering
 * @property array<int, array{heading: string|null, content: string}> $sections
 * @property string $hash
 * @property string $source_hash
 */
class DocumentVersion extends Model
{
    use HasAuthorship;

    /** @var array<int, string> */
    protected $fillable = [
        'document_type_id', 'lang', 'version', 'effective_from', 'published_at', 'published_by',
        'auto_numbering', 'sections', 'hash', 'source_hash',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'effective_from' => 'date',
        'published_at'   => 'datetime',
        'auto_numbering' => 'boolean',
        'sections'       => 'array',
    ];

    /**
     * @description Document type of the version.
     * @return BelongsTo
     */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    /**
     * @description Administrator who published the version (null for the versions of the migration).
     * @return BelongsTo
     */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }
}
