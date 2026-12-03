<?php
/**
 * @file AssetResource.php
 * @path app/Apps/JsCreator/Http/Resources/AssetResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Image of the own library with the signed URLs of the image and its thumbnail
 *   (never a path on the disk).
 * @dependencies App\Apps\JsCreator\Models\CreatorAsset, WorkspaceFiles (signed URLs).
 */

namespace App\Apps\JsCreator\Http\Resources;

use App\Apps\JsCreator\Support\WorkspaceFiles;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AssetResource extends JsonResource
{
    /**
     * @description Fields of the image.
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'kind'       => $this->kind ?? 'image',
            'name'       => $this->name,
            'mime'       => $this->mime,
            'width'      => $this->width,
            'height'     => $this->height,
            'size_bytes' => $this->size_bytes,
            'url'        => WorkspaceFiles::assetUrl($this->resource, 'original'),
            'thumb_url'  => WorkspaceFiles::assetUrl($this->resource, 'thumb'),
            'download_url' => WorkspaceFiles::assetUrl($this->resource, 'download'),
            'created_at' => AppTime::api($this->created_at),
            'deleted_at' => AppTime::api($this->deleted_at),
            // Templates and blocks using the image (only in the list - TemplateUsages::usedBy()).
            'used_by'    => $this->when($this->resource->relationLoaded('usedBy'), fn () => $this->resource->getRelation('usedBy')->values()->all()),
        ];
    }
}
