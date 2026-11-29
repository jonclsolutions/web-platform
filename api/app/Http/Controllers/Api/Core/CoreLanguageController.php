<?php

/**
 * @file CoreLanguageController.php
 * @path app/Http/Controllers/Api/Core/CoreLanguageController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The central languages of the installation (admin page Core → Jazyky,
 *   LanguageCatalog): list with where each language is offered, adding a language (code, name,
 *   optional icon), renaming it, its icon, and deleting it from the whole installation. The public
 *   applications only choose from these languages (TranslationController::saveLanguages()); the
 *   content of the core (legal documents, company profile texts) exists in them.
 * @note Deleting a language removes it from every application and its content everywhere
 *   (LanguageRemoval::everywhere()); the published versions of the legal documents stay. Czech,
 *   the built-in language, cannot be deleted.
 * @note Every change is written to the core audit log (module CoreLanguage).
 * @dependencies LanguageCatalog, LanguageRemoval, CoreLog (LogsActivity), public disk (icons).
 */

namespace App\Http\Controllers\Api\Core;

use App\Http\Controllers\Controller;
use App\Models\Core\CoreLog;
use App\Support\I18n\LanguageCatalog;
use App\Support\I18n\LanguageRemoval;
use App\Support\I18n\MissingTranslations;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CoreLanguageController extends Controller
{
    use LogsActivity;

    /** @var string Disk of the icons (public - shown on the public pages). */
    private const ICON_DISK = 'public';

    /** @var string Folder of the icons of the central languages. */
    private const ICON_FOLDER = 'translation_images/core';

    /** @var string Validation of an icon: raster only - SVG can carry scripts (finding #34). */
    private const ICON_RULE = 'file|image|mimes:png,jpg,jpeg,webp|max:512';

    /**
     * @description The central languages with their icon URL and where they are offered.
     * @return JsonResponse { data: [{code, name, isBuiltIn, iconUrl, apps: [{module, active}]}] }
     */
    public function index(): JsonResponse
    {
        $usage = LanguageCatalog::usage();

        return $this->respond(array_map(fn (array $lang) => [
            'code'      => $lang['code'],
            'name'      => $lang['name'],
            'isBuiltIn' => $lang['isBuiltIn'],
            'iconUrl'   => $this->iconUrl($lang['icon_path']),
            'apps'      => $usage[$lang['code']] ?? [],
        ], LanguageCatalog::all()));
    }

    /**
     * @description Adds a language to the catalog (no application offers it yet - each adds it in
     *   its window "Jazyky", switched off until its texts are complete).
     * @param Request $request `code` (2 lowercase letters), `name`, optional `icon`.
     * @return JsonResponse 201 { data: language }; 422 for a code already in the catalog.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:' . LanguageCatalog::CODE_PATTERN],
            'name' => 'required|string|max:50',
            'icon' => 'nullable|' . self::ICON_RULE,
        ], [
            'code.regex' => 'The language code must be 2 lowercase letters (e.g. sk, de, fr).',
        ]);
        $code = $data['code'];
        $name = trim(strip_tags($data['name']));
        if ($name === '') {
            return response()->json(['message' => 'The name is required.', 'errors' => ['name' => ['The name is required.']]], 422);
        }
        if (LanguageCatalog::find($code) !== null) {
            return response()->json(['message' => "The language '{$code}' already exists.", 'errors' => ['code' => ["The language '{$code}' already exists."]]], 422);
        }

        $iconPath = $request->hasFile('icon') ? $this->storeIcon($request->file('icon'), $code) : null;
        $added = false;
        LanguageCatalog::update(function (array $state) use ($code, $name, $iconPath, &$added) {
            if (!in_array($code, array_column($state['languages'], 'code'), true)) {
                $state['languages'][] = ['code' => $code, 'name' => $name, 'isBuiltIn' => false, 'icon_path' => $iconPath];
                $added = true;
            }
            return $state;
        });
        if (!$added) {
            // added meanwhile by another admin - the uploaded icon is not used
            $this->deleteIcon($iconPath);
            return response()->json(['message' => "The language '{$code}' already exists.", 'errors' => ['code' => ["The language '{$code}' already exists."]]], 422);
        }

        $this->logAction($request, CoreLog::class, 'create', 'CoreLanguage', "Language added: {$code} ({$name})", null, 'CoreLanguage');

        return $this->respond($this->summary($code), 201);
    }

    /**
     * @description Renames a language (everywhere it is shown: switchers, editors).
     * @param Request $request `name`.
     * @param string $code Language code.
     * @return JsonResponse { data: language }; 404 unknown code.
     */
    public function update(Request $request, string $code): JsonResponse
    {
        $code = strtolower($code);
        if (LanguageCatalog::find($code) === null) {
            return response()->json(['message' => "Language '{$code}' not found."], 404);
        }
        $data = $request->validate(['name' => 'required|string|max:50']);
        $name = trim(strip_tags($data['name']));
        if ($name === '') {
            return response()->json(['message' => 'The name is required.', 'errors' => ['name' => ['The name is required.']]], 422);
        }

        LanguageCatalog::update(function (array $state) use ($code, $name) {
            foreach ($state['languages'] as &$lang) {
                if ($lang['code'] === $code) {
                    $lang['name'] = $name;
                }
            }
            return $state;
        });
        $this->logAction($request, CoreLog::class, 'update', 'CoreLanguage', "Language renamed: {$code} ({$name})", null, 'CoreLanguage');

        return $this->respond($this->summary($code));
    }

    /**
     * @description Sets the icon (flag) of a language; without a file removes it.
     * @param Request $request `icon` (optional - none = remove the icon).
     * @param string $code Language code.
     * @return JsonResponse { data: language }; 404 unknown code.
     */
    public function icon(Request $request, string $code): JsonResponse
    {
        $code = strtolower($code);
        if (LanguageCatalog::find($code) === null) {
            return response()->json(['message' => "Language '{$code}' not found."], 404);
        }
        $request->validate(['icon' => 'nullable|' . self::ICON_RULE]);

        $newPath = $request->hasFile('icon') ? $this->storeIcon($request->file('icon'), $code) : null;
        $oldPath = null;
        LanguageCatalog::update(function (array $state) use ($code, $newPath, &$oldPath) {
            foreach ($state['languages'] as &$lang) {
                if ($lang['code'] === $code) {
                    $oldPath = $lang['icon_path'];
                    $lang['icon_path'] = $newPath;
                }
            }
            return $state;
        });
        if ($oldPath !== $newPath) {
            $this->deleteIcon($oldPath);
        }
        $this->logAction($request, CoreLog::class, 'update', 'CoreLanguage', ($newPath ? 'Icon set: ' : 'Icon removed: ') . $code, null, 'CoreLanguage', ['icon']);

        return $this->respond($this->summary($code));
    }

    /**
     * @description Deletes a language from the whole installation: from every application that
     *   offered it (their texts and content in it) and from the content of the core
     *   (LanguageRemoval::everywhere()). Czech cannot be deleted.
     * @param Request $request Current request.
     * @param string $code Language code.
     * @return JsonResponse 204; 403 Czech; 404 unknown code.
     */
    public function destroy(Request $request, string $code): JsonResponse
    {
        $code = strtolower($code);
        $lang = LanguageCatalog::find($code);
        if ($lang === null) {
            return response()->json(['message' => "Language '{$code}' not found."], 404);
        }
        if ($code === MissingTranslations::PRIMARY) {
            return response()->json(['message' => 'Built-in languages cannot be deleted.'], 403);
        }

        $modules = [];
        $iconPath = null;
        LanguageCatalog::update(function (array $state) use ($code, &$modules, &$iconPath) {
            foreach ($state['languages'] as $entry) {
                if ($entry['code'] === $code) {
                    $iconPath = $entry['icon_path'];
                }
            }
            $state['languages'] = array_values(array_filter($state['languages'], fn (array $entry) => $entry['code'] !== $code));
            foreach ($state['modules'] as $module => $entries) {
                if (in_array($code, array_column($entries, 'code'), true)) {
                    $modules[] = $module;
                }
                $state['modules'][$module] = array_values(array_filter($entries, fn (array $entry) => $entry['code'] !== $code));
            }
            return $state;
        });
        LanguageRemoval::everywhere($code, $modules);
        $this->deleteIcon($iconPath);

        $this->logAction($request, CoreLog::class, 'delete', 'CoreLanguage', "Language deleted: {$code} ({$lang['name']})", null, 'CoreLanguage');

        return response()->json(null, 204);
    }

    /**
     * @description One language as the list shows it.
     * @param string $code Language code.
     * @return array<string, mixed>
     */
    private function summary(string $code): array
    {
        $lang = LanguageCatalog::find($code) ?? ['code' => $code, 'name' => $code, 'isBuiltIn' => false, 'icon_path' => null];

        return [
            'code'      => $lang['code'],
            'name'      => $lang['name'],
            'isBuiltIn' => $lang['isBuiltIn'],
            'iconUrl'   => $this->iconUrl($lang['icon_path']),
            'apps'      => LanguageCatalog::usage()[$lang['code']] ?? [],
        ];
    }

    /**
     * @description Stores an icon under a name of its own (the extension of the real content,
     *   never of the client's name - the public disk is served from the application's origin).
     * @param UploadedFile $file Validated image.
     * @param string $code Language code.
     * @return string Stored path.
     */
    private function storeIcon(UploadedFile $file, string $code): string
    {
        return $file->storeAs(self::ICON_FOLDER, $code . '_' . Str::uuid() . '.' . $file->guessExtension(), self::ICON_DISK);
    }

    /**
     * @description Public URL of a stored icon.
     * @param string|null $path Stored path.
     * @return string|null
     */
    private function iconUrl(?string $path): ?string
    {
        return $path ? Storage::disk(self::ICON_DISK)->url($path) : null;
    }

    /**
     * @description Deletes an icon file that is no longer used (a failure is only logged).
     * @param string|null $path Stored path.
     * @return void
     */
    private function deleteIcon(?string $path): void
    {
        if (!$path) {
            return;
        }
        try {
            Storage::disk(self::ICON_DISK)->delete($path);
        } catch (\Throwable $e) {
            Log::warning('Failed to delete a language icon: ' . $e->getMessage());
        }
    }
}
