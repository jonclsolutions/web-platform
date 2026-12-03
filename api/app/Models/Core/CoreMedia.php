<?php
/**
 * @file CoreMedia.php
 * @path app/Models/Core/CoreMedia.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A medium of a public page changed in the admin (a "slot" of an application -
 *   AppManifest::mediaSlots()). No row = the page shows its default file. Written only by
 *   App\Support\Media\MediaStore.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @dependencies table core_media
 */

namespace App\Models\Core;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasAuthorship;

/**
 * @property int $id
 * @property string $module Application id (`web`, `shop`).
 * @property string $slot_key Key of the slot (`home.hero`).
 * @property string $type `image` | `video`.
 * @property string $path Main file on the public disk (an image: the widest variant up to the slot width).
 * @property array<int|string, string>|null $variants Images: width => path of each stored width.
 * @property string|null $poster_path Video: its poster image (WebP).
 * @property int|null $width Size of the stored image / declared size of a video.
 * @property int|null $height
 * @property int $size_bytes Size of the upload.
 * @property int|null $updated_by Admin who uploaded it.
 */
class CoreMedia extends Model
{
    use HasAuthorship;

    protected $table = 'core_media';

    protected $fillable = [
        'module', 'slot_key', 'type', 'path', 'variants', 'poster_path', 'width', 'height', 'size_bytes', 'updated_by',
    ];

    protected $casts = [
        'variants' => 'array',
        'width' => 'integer',
        'height' => 'integer',
        'size_bytes' => 'integer',
    ];
}
