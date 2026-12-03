<?php
/**
 * @file DocumentType.php
 * @path app/Models/Legal/DocumentType.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model representing a type of legal document (e.g., TOS, Privacy Policy).
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 */

namespace App\Models\Legal;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\Concerns\HasAuthorship;

/**
 * @description Defines the category/type of legal documents to organize related sections.
 * 
 * @property int $id The unique identifier for the document type.
 * @property string $slug The URL-friendly identifier for the document type.
 * @property string $title The human-readable title of the document.
 */
class DocumentType extends Model
{
    use HasAuthorship;

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    protected $fillable = ['slug', 'title'];

    /**
     * Get the sections associated with this document type.
     *
     * @return HasMany
     */
    public function sections(): HasMany
    {
        return $this->hasMany(DocumentSection::class);
    }
}