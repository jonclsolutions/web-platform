<?php
/**
 * @file CoreEmbedPlacement.php
 * @path app/Models/Core/CoreEmbedPlacement.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A part of another application placed at the end of a page of a host application
 *   (e.g. the reservation form on the home page of the website). Written only by
 *   CoreEmbedController (the whole list of a host at once); read through EmbedRegistry.
 * @dependencies table core_embed_placements
 */

namespace App\Models\Core;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $module Host application id (`web`).
 * @property string $page_key Page of the host (`home`).
 * @property string $embed_key Offered part (`booking.event.12`).
 * @property int $sort_order Order on the page (0 first).
 */
class CoreEmbedPlacement extends Model
{
    protected $table = 'core_embed_placements';

    protected $fillable = ['module', 'page_key', 'embed_key', 'sort_order'];

    protected $casts = ['sort_order' => 'integer'];
}
