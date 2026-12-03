<?php
/**
 * @file FontResource.php
 * @path app/Apps/JsCreator/Http/Resources/FontResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Own font with the signed URL of its file (loaded by the browser with FontFace).
 * @dependencies App\Apps\JsCreator\Models\CreatorFont, WorkspaceFiles (signed URL).
 */

namespace App\Apps\JsCreator\Http\Resources;

use App\Apps\JsCreator\Support\WorkspaceFiles;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FontResource extends JsonResource
{
    /**
     * @description Fields of the font.
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'family'     => $this->family,
            'weight'     => $this->weight,
            'style'      => $this->style,
            'format'     => $this->format,
            'size_bytes' => $this->size_bytes,
            'url'        => WorkspaceFiles::fontUrl($this->resource),
            'created_at' => AppTime::api($this->created_at),
            'deleted_at' => AppTime::api($this->deleted_at),
            // Templates and blocks using the font (only in the list - TemplateUsages::usedBy()).
            'used_by'    => $this->when($this->resource->relationLoaded('usedBy'), fn () => $this->resource->getRelation('usedBy')->values()->all()),
        ];
    }
}
