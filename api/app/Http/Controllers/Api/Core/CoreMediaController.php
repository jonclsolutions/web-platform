<?php
/**
 * @file CoreMediaController.php
 * @path app/Http/Controllers/Api/Core/CoreMediaController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Media of the public pages changed in the admin, for every application that declares
 *   them (AppManifest::mediaSlots(), mediaPermissions()): the Media tab of its texts and the visual
 *   editor list the slots with the stored files, upload a new image / video (+ poster) and go back
 *   to the default file of the page; the public pages ask for the stored media of their application.
 *   - Permissions of the application (`view` / `update`, the sysadmin passes) - checked here,
 *     because the module comes from the address.
 *   - Image: JPG / PNG / WebP (never SVG - it may carry a script, never animated), at most the KB
 *     of the slot, 12000 px per side and 40 Mpx ("decompression bomb", checked before decoding by
 *     MediaImage; the admin scales a larger image down in the browser first), stored upright, re-encoded as WebP without metadata (MediaStore). Video: MP4 /
 *     WebM up to the KB of the slot (20 MB - the upload limit of the server), stored without its
 *     metadata (MediaVideo); poster JPG / PNG / WebP up to 5 MB.
 *   - A refused file is a 422 with an `error_code` (MediaFileException) - the admin shows its own
 *     text for it instead of the English message.
 *   - Every change is written to the log of the application.
 * @dependencies App\Support\Media\MediaStore / MediaSlot / MediaImage / MediaFileException, AppRegistry,
 *   App\Traits\LogsActivity
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Controller;
use App\Support\Apps\AppRegistry;
use App\Support\Media\MediaFileException;
use App\Support\Media\MediaImage;
use App\Support\Media\MediaSlot;
use App\Support\Media\MediaStore;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;

class CoreMediaController extends Controller
{
    use LogsActivity;

    /** @var string Role that passes every permission check (see CheckPermission). */
    private const SYSADMIN_ROLE_NAME = 'sysadmin';

    /** @description Validation rule => error code of the 422 answer (the admin translates the code). */
    private const RULE_CODES = [
        'Required' => MediaFileException::UPLOAD_FAILED,
        'RequiredWithout' => MediaFileException::UPLOAD_FAILED,
        'File' => MediaFileException::UPLOAD_FAILED,
        'Mimes' => MediaFileException::TYPE,
        'Mimetypes' => MediaFileException::TYPE,
        'Max' => MediaFileException::SIZE,
    ];

    /**
     * @description Slots of an application with their stored media (the Media tab, the editor).
     * @param Request $request
     * @param string $module Application id.
     * @return JsonResponse 200 {slots: [{key, type, page, width, height, max_kb, default, media|null}], can_update};
     *   403 without the view permission; 404 an application without media management.
     */
    public function index(Request $request, string $module): JsonResponse
    {
        if ($refusal = $this->refuse($request, $module, 'view')) {
            return $refusal;
        }
        $stored = MediaStore::payloads($module);
        $slots = [];
        foreach (MediaStore::slots($module) as $key => $slot) {
            $slots[] = $slot->toArray() + ['media' => $stored[$key] ?? null];
        }

        return $this->respond([
            'slots' => $slots,
            'can_update' => $this->allowed($request, $module, 'update'),
        ]);
    }

    /**
     * @description Uploads a new file of a slot: an image (`file`), a video (`file`) with an
     *   optional poster (`poster`), or a new poster alone of a stored video.
     * @param Request $request Multipart `file` / `poster`.
     * @param string $module Application id.
     * @param string $slot Key of the slot.
     * @return JsonResponse 200 {media}; 403; 404 unknown slot; 422 {message, error_code, field, errors}
     *   (MediaFileException codes: type, size, an upload that did not arrive, unreadable / animated /
     *   too large image, poster without a video, unreadable video, busy slot).
     */
    public function store(Request $request, string $module, string $slot): JsonResponse
    {
        if ($refusal = $this->refuse($request, $module, 'update')) {
            return $refusal;
        }
        $definition = MediaStore::slots($module)[$slot] ?? null;
        if (!$definition) {
            return response()->json(['message' => 'Unknown media slot.'], 404);
        }
        // the dimensions / pixels of an image are checked by MediaImage before decoding
        $image = ['file', 'mimes:jpg,jpeg,png,webp', 'mimetypes:' . implode(',', MediaImage::TYPES)];
        $rules = $definition->type === MediaSlot::IMAGE
            ? ['file' => ['required', ...$image, 'max:' . $definition->maxKb]]
            : [
                'file' => ['nullable', 'required_without:poster', 'file', 'mimes:mp4,webm', 'mimetypes:video/mp4,video/webm', 'max:' . $definition->maxKb],
                'poster' => ['nullable', ...$image, 'max:' . MediaSlot::POSTER_MAX_KB],
            ];
        try {
            $this->validateUpload($request, $rules);
            $media = $definition->type === MediaSlot::IMAGE
                ? MediaStore::storeImage($module, $definition, $request->file('file'), $request->user()?->id)
                : MediaStore::storeVideo($module, $definition, $request->file('file'), $request->file('poster'), $request->user()?->id);
        } catch (MediaFileException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error_code' => $e->errorCode,
                'field' => $e->field,
                'errors' => [$e->field => [$e->getMessage()]],
            ], 422);
        }

        $this->logAction($request, AppRegistry::logModel($module), 'update', "Media:{$module}",
            "Uploaded the {$definition->type} of the media slot '{$slot}'", $media->id, 'CoreMedia', ['file', 'poster']);

        return $this->respond(['media' => MediaStore::payload($media)]);
    }

    /**
     * @description Back to the default file of the page (the stored files are deleted).
     * @param Request $request
     * @param string $module Application id.
     * @param string $slot Key of the slot.
     * @return JsonResponse 200 {media: null}; 403; 404 unknown slot.
     */
    public function destroy(Request $request, string $module, string $slot): JsonResponse
    {
        if ($refusal = $this->refuse($request, $module, 'update')) {
            return $refusal;
        }
        if (!isset(MediaStore::slots($module)[$slot])) {
            return response()->json(['message' => 'Unknown media slot.'], 404);
        }
        if (MediaStore::reset($module, $slot)) {
            $this->logAction($request, AppRegistry::logModel($module), 'update', "Media:{$module}",
                "Reset the media slot '{$slot}' to the default file", null, 'CoreMedia');
        }

        return $this->respond(['media' => null]);
    }

    /**
     * @description Stored media of an application for its public pages (no admin data - paths,
     *   widths, the poster). Slots without an upload are not listed (the page shows its default).
     * @param string $module Application id.
     * @return JsonResponse 200 {slot: media}; 404 an application without media management.
     */
    public function publicIndex(string $module): JsonResponse
    {
        if (AppRegistry::app($module)?->mediaPermissions() === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        $media = [];
        foreach (MediaStore::payloads($module) as $key => $payload) {
            unset($payload['size_bytes']);
            $media[$key] = $payload;
        }

        return $this->respond((object) $media);
    }

    /**
     * @description Validates the upload; the first failure becomes a MediaFileException with its
     *   code (an upload the server did not receive whole - over the PHP limit, a broken connection -
     *   counts as UPLOAD_FAILED, not as a missing file).
     * @param Request $request Multipart request.
     * @param array<string, list<string>> $rules Rules per field.
     * @return void
     * @throws MediaFileException
     */
    private function validateUpload(Request $request, array $rules): void
    {
        foreach (array_keys($rules) as $field) {
            $file = $request->file($field);
            if ($file instanceof UploadedFile && !$file->isValid()) {
                throw new MediaFileException(MediaFileException::UPLOAD_FAILED, 'The file was not uploaded completely.', $field);
            }
        }
        $validator = Validator::make($request->all(), $rules);
        if (!$validator->fails()) {
            return;
        }
        foreach ($validator->failed() as $field => $failedRules) {
            foreach (array_keys($failedRules) as $rule) {
                $code = self::RULE_CODES[$rule] ?? MediaFileException::TYPE;
                throw new MediaFileException($code, (string) $validator->errors()->first($field), (string) $field);
            }
        }
    }

    /**
     * @description Refusal of an action without the permission of the application.
     * @param Request $request
     * @param string $module Application id.
     * @param string $action view | update.
     * @return JsonResponse|null 404 / 403 answer, null when allowed.
     */
    private function refuse(Request $request, string $module, string $action): ?JsonResponse
    {
        if (AppRegistry::app($module)?->mediaPermissions() === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        if ($this->allowed($request, $module, $action)) {
            return null;
        }
        if ($action === 'update') {
            $this->logAction($request, AppRegistry::logModel($module), 'update_denied', "Media:{$module}",
                "Denied change of the media of {$module} (missing permission).", null, 'CoreMedia');
        }

        return response()->json(['message' => 'You do not have permission to manage the media of this application.'], 403);
    }

    /**
     * @param Request $request
     * @param string $module Application id.
     * @param string $action view | update.
     * @return bool Whether the signed-in user may do it (the sysadmin always; update implies view).
     */
    private function allowed(Request $request, string $module, string $action): bool
    {
        $user = $request->user();
        if (!$user) {
            return false;
        }
        if ($user->roles()->where('role_name', self::SYSADMIN_ROLE_NAME)->exists()) {
            return true;
        }
        $permissions = AppRegistry::app($module)?->mediaPermissions() ?? [];
        $granted = (array) ($user->permissions ?? []);
        $needed = $action === 'view' ? [$permissions['view'] ?? null, $permissions['update'] ?? null] : [$permissions['update'] ?? null];

        return count(array_intersect(array_filter($needed), $granted)) > 0;
    }
}
