<?php
/**
 * @file WebJobApplicationController.php
 * @path app/Apps/Web/Http/Controllers/WebJobApplicationController.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Manages the lifecycle of job applications, including document handling (CVs), status updates, and soft-delete administrative workflows.
 *   The application form of the website has its own action publicStore() (position by slug, the
 *   consent kept, the id answered - audit of the public part 2026-11).
 */

namespace App\Apps\Web\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Apps\Web\Models\WebJobApplication;
use App\Apps\Web\Models\WebJob;
use App\Apps\Web\Models\WebLog;
use App\Apps\Web\Http\Resources\WebJobApplicationResource;
use App\Apps\Web\Http\Requests\WebJobApplication\StorePublicJobApplicationRequest;
use App\Apps\Web\Http\Requests\WebJobApplication\StoreWebJobApplicationRequest;
use App\Apps\Web\Http\Requests\WebJobApplication\UpdateWebJobApplicationRequest;
use App\Support\Time\AppTime;
use App\Traits\HandlesAttachments;
use App\Traits\LogsActivity;
use App\Support\I18n\MissingTranslations;
use App\Support\Legal\LegalDocuments;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Traits\AppliesSafeSorting;
use App\Support\Http\PerPage;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;

/**
 * @description Controller responsible for processing incoming job applications and managing applicant records.
 * @note Implements file storage logic for CV uploads (via HandlesAttachments) and integrates with the central logging system.
 */
class WebJobApplicationController extends Controller
{
    use HandlesAttachments, AppliesSafeSorting;
    use LogsActivity;

    /**
     * @description Storage folder of the CV uploads on the private disk (default of storeSingleAttachment()).
     */
    private const CV_FOLDER = 'web/cv_files';

    /**
     * @description Request keys of a new application never copied into the audit log: the
     *   personal fields of the model (masked in the changes as well) and the CV (its file name).
     */
    private const LOG_PRIVATE_KEYS = [...WebJobApplication::AUDIT_MASKED, 'cv_file'];

    /**
     * @description Fields the job applications may be filtered by with the conditions of the filter builder
     *   (ListFilter).
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id'            => ListField::number('id'),
            'first_name'    => ListField::text('first_name'),
            'last_name'     => ListField::text('last_name'),
            'email'         => ListField::text('email'),
            'position_name' => ListField::text('position_name'),
            'state'         => ListField::choice('state'),
            'created_at'    => ListField::date('created_at'),
        ];
    }

    /**
     * Retrieves a paginated list of job applications with optional search and filtering.
     */
    public function index(Request $request)
    {
        $perPage = PerPage::of($request);
        $onlyTrashed = filter_var($request->input('only_trashed', false), FILTER_VALIDATE_BOOLEAN);

        $query = WebJobApplication::query();
        $onlyTrashed ? $query->onlyTrashed() : $query->withoutTrashed();

        if ($s = $request->input('search')) {
            $query->where(fn($q) => $q->whereRaw(Like::sql('first_name'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('last_name'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('email'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('position_name'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('state'), [Like::pattern((string) $s)]));
        }

        // Exact match - the ID is numeric, LIKE makes no sense here.
        if ($request->filled('id')) {
            $query->where('id', $request->input('id'));
        }

        foreach (['first_name', 'last_name', 'email', 'position_name', 'state'] as $f) {
            if ($request->filled($f)) {
                $query->whereRaw(Like::sql($f), [Like::pattern((string) $request->input($f))]);
            }
        }

        if ($request->filled('created_at')) {
            AppTime::whereDay($query, 'created_at', $request->created_at); // the day of the person (issue #86)
        }

        // Conditions of the filter builder (field · operator · value, ListFilter).
        ListFilter::apply($query, $request, $this->filterFields());

        $this->applySorting($query, $request, 'id', 'desc');

        // list preset of a calendar link ("waiting for you" - the same records as its counter)
        match ($request->input('preset')) {
            'new' => $query->where('state', 'new'),
            default => null,
        };

        // admin charts and reports: only the chart columns and the date of the chosen period
        if ($this->isReportRequest($request)) {
            return $this->respondReport($request, $query, WebJobApplicationResource::class, ['position_name', 'state']);
        }

        $noPagination = filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN);
        $data = $noPagination ? $query->get() : $query->paginate($perPage);

        if ($noPagination) {
            return $this->respond(WebJobApplicationResource::collection($data));
        }

        return $this->respondPaginated($data, WebJobApplicationResource::class);
    }

    /**
     * Persists a new job application and handles CV file storage.
     * @note The audit log names the position only - no applicant's name, contact or CV file name
     *   (LOG_PRIVATE_KEYS), so an erased application leaves no copy in the log.
     */
    public function store(StoreWebJobApplicationRequest $request): JsonResponse
    {
        $validatedData = $request->validated();
        unset($validatedData['cv_file']);
        $application = $this->createApplication($request, $validatedData);

        return $application === null
            ? response()->json(['message' => 'Creation failed.'], 500)
            : $this->respond(new WebJobApplicationResource($application->load('attachments')), 201);
    }

    /**
     * @description The job application of the website (public route, PublicFormGuard in front):
     *   - the position comes from the slug of an open position, its title in the primary language
     *     (VP-24) - never a text from the browser;
     *   - the consent is kept with its time and the privacy policy version of the page's language
     *     (VP-13);
     *   - the answer is only the id - no copy of the record, no link to the CV (VP-23).
     * @param StorePublicJobApplicationRequest $request Validated public form.
     * @return JsonResponse 201 {id} | 500
     */
    public function publicStore(StorePublicJobApplicationRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $job = WebJob::where('slug', $validated['job'])->where('is_active', true)->firstOrFail();
        $titles = array_filter((array) $job->title_i18n, fn ($title) => is_string($title) && trim($title) !== '');

        $application = $this->createApplication($request, [
            'first_name'                => $validated['first_name'],
            'last_name'                 => $validated['last_name'],
            'email'                     => $validated['email'],
            'phone'                     => $validated['phone'] ?? null,
            'message'                   => $validated['message'] ?? null,
            'position_name'             => mb_substr((string) ($titles[MissingTranslations::PRIMARY] ?? reset($titles) ?: $job->slug), 0, 150),
            'privacy_consent_at'        => now(),
            'privacy_policy_version_id' => LegalDocuments::versionIdFor('gdpr', $validated['lang'] ?? null),
        ]);

        return $application === null
            ? response()->json(['message' => 'Creation failed.'], 500)
            : response()->json(['data' => ['id' => $application->id]], 201);
    }

    /**
     * @description Creates the application with its CV and logs it (the position only).
     * @param Request $request Request with the CV (`cv_file`).
     * @param array<string, mixed> $data Columns of the new application.
     * @return WebJobApplication|null Null when the creation failed (reported and logged).
     */
    private function createApplication(Request $request, array $data): ?WebJobApplication
    {
        try {
            $application = WebJobApplication::create($data);

            $this->storeSingleAttachment($request, $application, self::CV_FOLDER, 'cv_file');

            $this->logAction($request, WebLog::class, 'create', 'WebJobApplication', "New job application for position: {$application->position_name}", $application->id, 'WebJobApplication', self::LOG_PRIVATE_KEYS);

            return $application;
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, WebLog::class, 'error', 'WebJobApplication', "Error creating job application: " . $e->getMessage(), null, null, self::LOG_PRIVATE_KEYS);
            return null;
        }
    }

    /**
     * Retrieves the details of a single job application by ID, including soft-deleted ones.
     */
    public function show($id): JsonResponse
    {
        $jobApplication = WebJobApplication::withTrashed()->with('attachments')->findOrFail($id);
        return $this->respond(new WebJobApplicationResource($jobApplication));
    }

    /**
     * Updates an existing application and replaces the CV file if a new one is provided.
     */
    public function update(UpdateWebJobApplicationRequest $request, $id): JsonResponse
    {
        $jobApplication = WebJobApplication::withTrashed()->findOrFail($id);

        try {
            $validated = $request->validated();
            unset($validated['cv_file']);

            $jobApplication->update($validated);

            $this->storeSingleAttachment($request, $jobApplication, self::CV_FOLDER, 'cv_file');

            $this->logAction(
                $request,
                WebLog::class,
                'update',
                'WebJobApplication',
                "Updated job application ID: {$id}. State: " . ($validated['state'] ?? 'unchanged'),
                (int) $id,
                'WebJobApplication'
            );

            return $this->respond(new WebJobApplicationResource($jobApplication->fresh()->load('attachments')));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction(
                $request,
                WebLog::class,
                'error',
                'WebJobApplication',
                "Error updating job application ID: {$id}. Error: " . $e->getMessage(),
                (int) $id,
                'WebJobApplication'
            );
            return response()->json(['message' => 'Update failed.'], 500);
        }
    }

    /**
     * Deletes an application, optionally performing a hard delete to remove associated files.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $item = WebJobApplication::withTrashed()->with('attachments')->findOrFail($id);

        try {
            $forceDelete = filter_var($request->input('force_delete', false), FILTER_VALIDATE_BOOLEAN);

            if ($forceDelete) {
                $this->deleteAllAttachments($item);
                $item->forceDelete();
            } else {
                $item->delete();
            }

            $this->logAction($request, WebLog::class, $forceDelete ? 'hard_delete' : 'soft_delete', 'WebJobApplication', "Deleted job application ID: $id", (int) $id, 'WebJobApplication');

            return response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, WebLog::class, 'error', 'WebJobApplication', "Error deleting job application ID: $id. Error: " . $e->getMessage(), (int) $id, 'WebJobApplication');
            return response()->json(['message' => 'Deletion failed.'], 500);
        }
    }

    /**
     * @description Deletes the selected applicants in ONE request (TableBuilderComponent
     * onBulkDeleteClick() → POST web/job_applications/bulk-delete).
     * @note Repeats the logic of `destroy()` on purpose instead of a generic
     * `Model::destroy($ids)`, which would skip deleting the attachments
     * (`deleteAllAttachments()`) on `force_delete=true` and leave orphaned CV files.
     * @param Request $request Body `{ ids: number[], force_delete?: boolean }`.
     */
    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids'          => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*'        => ['integer'],
            'force_delete' => ['sometimes', 'boolean'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));
        $forceDelete = filter_var($validated['force_delete'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $requestedCount = count($ids);
        $deletedCount = 0;

        try {
            DB::transaction(function () use ($ids, $forceDelete, &$deletedCount) {
                $items = WebJobApplication::withTrashed()->with('attachments')->whereIn('id', $ids)->get();

                foreach ($items as $item) {
                    if ($forceDelete) {
                        $this->deleteAllAttachments($item);
                        $item->forceDelete();
                    } else {
                        $item->delete();
                    }
                    $deletedCount++;
                }
            });
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, WebLog::class, 'error', 'WebJobApplication', "Error during bulk deletion of job applications: " . $e->getMessage());
            return response()->json(['message' => 'Bulk deletion failed.'], 500);
        }

        $skippedCount = $requestedCount - $deletedCount;
        $idsPreview = implode(',', array_slice($ids, 0, 50)) . (count($ids) > 50 ? '...' : '');

        $this->logAction(
            $request,
            WebLog::class,
            $forceDelete ? 'hard_delete_bulk' : 'soft_delete_bulk',
            'WebJobApplication',
            'Bulk ' . ($forceDelete ? 'permanent ' : '') . "deletion of {$deletedCount} job applications (requested {$requestedCount}, IDs: {$idsPreview}).",
            null,
            'WebJobApplication'
        );

        return $this->respond([
            'deleted_count' => $deletedCount,
            'skipped_count' => $skippedCount,
            'requested'     => $requestedCount,
        ]);
    }

    /**
     * Restores a soft-deleted application.
     */
    public function restore(Request $request, $id): JsonResponse
    {
        $item = WebJobApplication::withTrashed()->findOrFail($id);

        try {
            $item->restore();

            $this->logAction($request, WebLog::class, 'restore', 'WebJobApplication', "Restored job application ID: $id", (int) $id, 'WebJobApplication');

            return $this->respond(new WebJobApplicationResource($item->load('attachments')));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, WebLog::class, 'error', 'WebJobApplication', "Error restoring job application ID: $id. Error: " . $e->getMessage(), (int) $id, 'WebJobApplication');
            return response()->json(['message' => 'Restoration failed.'], 500);
        }
    }

    /**
     * Permanently deletes all trashed applications and their associated files.
     */
    public function forceDeleteAllTrashed(Request $request): JsonResponse
    {
        try {
            $trashed = WebJobApplication::onlyTrashed()->with('attachments')->get();
            $count = $trashed->count();

            foreach ($trashed as $item) {
                $this->deleteAllAttachments($item);
                $item->forceDelete();
            }

            $this->logAction($request, WebLog::class, 'force_delete_all', 'WebJobApplication', "Emptied job application trash. Count: $count");

            return response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, WebLog::class, 'error', 'WebJobApplication', "Error emptying job application trash. Error: " . $e->getMessage());
            return response()->json(['message' => 'Emptying trash failed.'], 500);
        }
    }
}
