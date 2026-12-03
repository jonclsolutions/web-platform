<?php
/**
 * @file DocumentSection.php
 * @path app/Models/Legal/DocumentSection.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model representing a section within a legal document.
 * @note The content is plain text (the website writes it as text, paragraphs by new lines) - any
 *   HTML is turned into text on save (PlainText).
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 */

namespace App\Models\Legal;

use App\Support\I18n\PlainText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Concerns\HasAuthorship;

/**
 * @description Manages content sections for various legal documents, supporting multi-language content.
 * 
 * @property int $id The unique identifier for the document section.
 * @property int $document_type_id The ID of the parent document type.
 * @property int $position The display order index for the section.
 * @property string $heading The title or heading of the section.
 * @property string $content The body content of the section.
 * @property string $lang The language code for the section content.
 */
class DocumentSection extends Model
{
    use HasAuthorship;

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    protected $fillable = [
        'document_type_id', 
        'position', 
        'heading', 
        'content', 
        'lang'
    ];

    /**
     * @description Saves the content as plain text (`<br>` → new line, other tags removed).
     * @param string|null $value Content.
     * @return void
     */
    public function setContentAttribute(?string $value): void
    {
        $this->attributes['content'] = $value === null ? null : PlainText::fromHtml($value);
    }

    /**
     * Get the document type that owns this section.
     *
     * @return BelongsTo
     */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }
}