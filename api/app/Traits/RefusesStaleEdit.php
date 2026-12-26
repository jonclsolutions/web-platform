<?php

/**
 * @file RefusesStaleEdit.php
 * @path app/Traits/RefusesStaleEdit.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Controllers of records edited by a form: a change made meanwhile by somebody else is not overwritten.
 * @dependencies HasEditVersion of the model
 */

namespace App\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait RefusesStaleEdit
{
    /**
     * @description The refusal of a form opened before somebody else saved the record.
     * @param Request $request `edit_version` = the fingerprint the form was opened with; without it (other clients) nothing is checked.
     * @param Model $model The stored record (HasEditVersion).
     * @return JsonResponse|null 409 RECORD_CHANGED, null = go on.
     */
    protected function staleEdit(Request $request, Model $model): ?JsonResponse
    {
        $opened = $request->input('edit_version');

        return is_string($opened) && $opened !== '' && $opened !== $model->editVersion()
            ? response()->json(['message' => 'Somebody changed the record meanwhile.', 'error_code' => 'RECORD_CHANGED'], 409)
            : null;
    }
}
