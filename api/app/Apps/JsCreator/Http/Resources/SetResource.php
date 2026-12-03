<?php

/**
 * @file SetResource.php
 * @path app/Apps/JsCreator/Http/Resources/SetResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Set: name, caption pattern and its templates in their order (name, size, output
 *   format, thumbnail, whether it is in the trash - such a template is skipped when generating).
 * @dependencies CreatorSet (templates loaded), WorkspaceFiles.
 */

namespace App\Apps\JsCreator\Http\Resources;

use App\Apps\JsCreator\Models\CreatorTemplate;
use App\Apps\JsCreator\Support\WorkspaceFiles;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SetResource extends JsonResource
{
    /**
     * @description Fields of the set.
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'section'          => $this->section,
            'name'             => $this->name,
            'caption_template' => $this->caption_template,
            'templates'        => $this->templates->map(fn (CreatorTemplate $template) => [
                'id'            => $template->id,
                'name'          => $template->name,
                'width'         => $template->width,
                'height'        => $template->height,
                'output_format' => $template->output_format,
                'thumb_url'     => WorkspaceFiles::templateThumbUrl($template),
                'trashed'       => $template->trashed(),
            ])->values()->all(),
            'created_at'       => AppTime::api($this->created_at),
            'updated_at'       => AppTime::api($this->updated_at),
            'deleted_at'       => AppTime::api($this->deleted_at),
        ];
    }
}
