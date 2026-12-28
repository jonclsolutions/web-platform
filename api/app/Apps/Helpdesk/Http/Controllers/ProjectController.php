<?php
/**
 * @file ProjectController.php
 * @path app/Apps/Helpdesk/Http/Controllers/ProjectController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Projects of the Helpdesk (helpdesk/projects): the list, one project, create and save
 *   with its contacts as one whole, a new support code, the key of the button (made, replaced,
 *   removed), closing and opening, deletion.
 * @note Reports belong to a project by its id - a new code or key never touches them.
 * @security The key is in the answer that made it and nowhere else; replacing or removing a key and
 *   deleting a project are confirmed by the own password. The log rows carry neither the code, the
 *   key nor a contact.
 * @dependencies HelpdeskProject, SaveProjectRequest, ProjectResource, ListFilter, LogsActivity,
 *   RequiresPasswordConfirmation.
 */

namespace App\Apps\Helpdesk\Http\Controllers;

use App\Apps\Helpdesk\Http\Requests\SaveProjectRequest;
use App\Apps\Helpdesk\Http\Resources\ProjectResource;
use App\Apps\Helpdesk\Models\HelpdeskLog;
use App\Apps\Helpdesk\Models\HelpdeskProject;
use App\Http\Controllers\Controller;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Http\PerPage;
use App\Traits\AppliesSafeSorting;
use App\Traits\LogsActivity;
use App\Traits\RequiresPasswordConfirmation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProjectController extends Controller
{
    use AppliesSafeSorting, LogsActivity, RequiresPasswordConfirmation;

    /** @description Request fields never written into the log (people of the client). */
    public const LOG_PRIVATE_KEYS = ['contacts', 'note'];

    /**
     * @description Fields of the filter builder of the list.
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        $flag = fn (string $yes, callable $apply) => function (Builder $query, string $op, array $values) use ($yes, $apply): void {
            $query->where(function (Builder $any) use ($values, $yes, $apply) {
                foreach ($values as $value) {
                    $any->orWhere(fn (Builder $one) => $apply($one, $value === $yes));
                }
            }, null, null, $op === 'eq' ? 'and' : 'and not');
        };

        return [
            'id' => ListField::number('id'),
            'name' => ListField::text('name'),
            'client' => ListField::text('client'),
            'domain' => ListField::text('domain'),
            'type' => ListField::choice('type', HelpdeskProject::TYPES),
            'status' => ListField::choice(null, ['open', 'closed'], $flag('closed', fn (Builder $q, bool $closed) => $q->where('is_closed', $closed))),
            'connection' => ListField::choice(null, ['button', 'code'], $flag('button',
                fn (Builder $q, bool $button) => $button ? $q->whereNotNull('secret_changed_at') : $q->whereNull('secret_changed_at'))),
            'created_at' => ListField::date('created_at'),
        ];
    }

    /**
     * @description The projects with the number of their contacts.
     * @param Request $request search, filter conditions, sort_by / sort_direction, page / per_page.
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = HelpdeskProject::query()->withCount('contacts');
        if ($request->filled('search')) {
            $text = (string) $request->input('search');
            $query->where(function (Builder $group) use ($text) {
                foreach (['name', 'client', 'domain'] as $column) {
                    Like::contains($group, $column, $text, 'or');
                }
            });
        }
        ListFilter::apply($query, $request, $this->filterFields());
        $this->applySorting($query, $request, 'created_at', 'desc');

        return $this->respondPaginated($query->paginate(PerPage::of($request)), ProjectResource::class);
    }

    /**
     * @param int $id
     * @return JsonResponse
     */
    public function show(int $id): JsonResponse
    {
        return $this->respond(new ProjectResource(HelpdeskProject::with('contacts')->findOrFail($id)));
    }

    /**
     * @description A new project - its support code works at once.
     * @param SaveProjectRequest $request
     * @return JsonResponse 201; 422 PROJECT_LIMIT over the limit of projects.
     */
    public function store(SaveProjectRequest $request): JsonResponse
    {
        if (HelpdeskProject::query()->count() >= (int) config('helpdesk.max_projects')) {
            return response()->json(['message' => 'The most projects were reached.', 'error_code' => 'PROJECT_LIMIT'], 422);
        }
        $project = DB::transaction(function () use ($request) {
            $project = HelpdeskProject::create($request->safe()->except('contacts'));
            $this->saveContacts($project, (array) $request->validated('contacts', []));

            return $project;
        });
        $this->log($request, 'project_created', "Project \"{$project->name}\" (ID: {$project->id}) was created.", $project);

        return $this->respond(new ProjectResource($project->load('contacts')), 201);
    }

    /**
     * @description Saves the project with its contacts (a request without `contacts` keeps them).
     * @param SaveProjectRequest $request
     * @param int $id
     * @return JsonResponse
     */
    public function update(SaveProjectRequest $request, int $id): JsonResponse
    {
        $project = HelpdeskProject::findOrFail($id);
        DB::transaction(function () use ($request, $project) {
            $project->fill($request->safe()->except('contacts'))->save();
            if ($request->has('contacts')) {
                $this->saveContacts($project, (array) $request->validated('contacts', []));
            }
        });
        $this->log($request, 'project_updated', "Project \"{$project->name}\" (ID: {$project->id}) was saved.", $project);

        return $this->respond(new ProjectResource($project->load('contacts')));
    }

    /**
     * @description A new support code; the old one stops working at once.
     * @param Request $request
     * @param int $id
     * @return JsonResponse
     */
    public function renewCode(Request $request, int $id): JsonResponse
    {
        $project = HelpdeskProject::findOrFail($id);
        $project->renewSupportCode();
        $project->save();
        $this->log($request, 'code_changed', "New support code of the project \"{$project->name}\" (ID: {$project->id}).", $project);

        return $this->respond(new ProjectResource($project->load('contacts')));
    }

    /**
     * @description A key of the button, shown once. Replacing an existing one (it stops working at
     *   once) is confirmed by the own password.
     * @param Request $request
     * @param int $id
     * @return JsonResponse { project, key }; 403 PASSWORD_CONFIRMATION_REQUIRED
     */
    public function renewKey(Request $request, int $id): JsonResponse
    {
        $project = HelpdeskProject::findOrFail($id);
        if ($project->secret_changed_at !== null && ($refused = $this->requirePasswordConfirmation($request, "helpdesk-key:{$project->id}"))) {
            return $refused;
        }
        $key = $project->renewKey();
        $project->save();
        $this->log($request, 'key_changed', "New key of the button of the project \"{$project->name}\" (ID: {$project->id}).", $project);

        return $this->respond(['project' => new ProjectResource($project->load('contacts')), 'key' => $key])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * @description Removes the key: the button of the client opens the Helpdesk without the project.
     * @param Request $request
     * @param int $id
     * @return JsonResponse 403 PASSWORD_CONFIRMATION_REQUIRED
     */
    public function removeKey(Request $request, int $id): JsonResponse
    {
        $project = HelpdeskProject::findOrFail($id);
        if ($refused = $this->requirePasswordConfirmation($request, "helpdesk-key:{$project->id}")) {
            return $refused;
        }
        $project->forceFill(['secret' => null, 'secret_changed_at' => null, 'secret_used_at' => null])->save();
        $this->log($request, 'key_removed', "The key of the button of the project \"{$project->name}\" (ID: {$project->id}) was removed.", $project);

        return $this->respond(new ProjectResource($project->load('contacts')));
    }

    /**
     * @description Closes a project (the code, the key and the e-mails of the contacts stop working,
     *   its reports stay) or opens it again.
     * @param Request $request { closed: bool }
     * @param int $id
     * @return JsonResponse
     */
    public function close(Request $request, int $id): JsonResponse
    {
        $closed = (bool) $request->validate(['closed' => 'required|boolean'])['closed'];
        $project = HelpdeskProject::findOrFail($id);
        if ($project->is_closed !== $closed) {
            $project->forceFill(['is_closed' => $closed, 'closed_at' => $closed ? now() : null])->save();
            $this->log($request, $closed ? 'project_closed' : 'project_reopened',
                "Project \"{$project->name}\" (ID: {$project->id}) was " . ($closed ? 'closed.' : 'opened again.'), $project);
        }

        return $this->respond(new ProjectResource($project->load('contacts')));
    }

    /**
     * @description Deletes a project without reports, with its contacts (confirmed by the own password).
     * @param Request $request
     * @param int $id
     * @return JsonResponse 204; 403 PASSWORD_CONFIRMATION_REQUIRED; 409 PROJECT_HAS_TICKETS
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $project = HelpdeskProject::findOrFail($id);
        if ($project->tickets()->exists()) {
            return response()->json(['message' => 'A project with reports is closed, not deleted.', 'error_code' => 'PROJECT_HAS_TICKETS'], 409);
        }
        if ($refused = $this->requirePasswordConfirmation($request, "helpdesk-delete:{$project->id}")) {
            return $refused;
        }
        $project->delete();
        $this->log($request, 'project_deleted', "Project \"{$project->name}\" (ID: {$project->id}) was deleted.", $project);

        return response()->json(null, 204);
    }

    /**
     * @description Replaces the contacts of a project.
     * @param HelpdeskProject $project
     * @param array<int, array{name: string, email: string}> $contacts
     * @return void
     */
    private function saveContacts(HelpdeskProject $project, array $contacts): void
    {
        $project->contacts()->whereNotIn('email', array_column($contacts, 'email'))->delete();
        foreach ($contacts as $contact) {
            $project->contacts()->updateOrCreate(['email' => $contact['email']], ['name' => $contact['name']]);
        }
    }

    /**
     * @description One row of the log (without the contacts and the note).
     * @param Request $request
     * @param string $event
     * @param string $description
     * @param HelpdeskProject $project
     * @return void
     */
    private function log(Request $request, string $event, string $description, HelpdeskProject $project): void
    {
        $this->logAction($request, HelpdeskLog::class, $event, 'HelpdeskProject', $description, $project->id, 'HelpdeskProject', self::LOG_PRIVATE_KEYS);
    }
}
