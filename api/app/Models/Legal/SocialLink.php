<?php
/**
 * @file SocialLink.php
 * @path app/Models/Legal/SocialLink.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model for managing social media link associations.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 */

namespace App\Models\Legal;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasAuthorship;

/**
 * @description Stores links to external social media profiles used across the site footer or contact pages.
 * 
 * @property int $id The unique identifier.
 */
class SocialLink extends Model
{
    use HasAuthorship;

    /**
     * @var string The table associated with the model.
     */
    protected $table = 'legal_social_links';

    /**
     * @var array<int, mixed> The attributes that aren't mass assignable.
     */
    protected $guarded = [];
}