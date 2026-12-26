<?php
/**
 * @file RecordHistory.php
 * @path app/Support/History/RecordHistory.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The history of records (issue #82) - like the history of a work item in Azure
 *   DevOps: every change of a record (and of its parts) as one entry `core_record_history` with
 *   the time, who (Actor), the event and the changed fields `old → new`. Its own table, not the
 *   audit log: the log stays the audit (also refused actions, IP addresses), the history is
 *   the story of one record and lives as long as the record.
 * @note Registry of the types: the core ones here (coreTypes()), the ones of the applications in
 *   AppManifest::historyModels(). A model writes its entries through HasHistory (model events).
 * @note Values: the history shows values (decision of the owner) - also personal data; only an
 *   account that may read the record reads them, and they go away with the record (forget():
 *   the record deleted for good, an anonymisation; PruneRecordHistoryCommand catches rows deleted
 *   without model events). Never stored: hidden attributes, secrets (passwords, tokens, keys),
 *   encrypted values - only THAT they changed; timestamps and the author columns; attributes the
 *   application changes by itself (UNTRACKED_ATTRIBUTES). A value longer than MAX_VALUE_LENGTH
 *   is cut (`truncated`). A reference (`*_id`) keeps the name of the record too (`old_label` /
 *   `new_label`); technical attributes of a model (`HISTORY_SKIPPED`, e.g. the storage path of an
 *   attachment) are left out; changes in the request that created a record go into its entry
 *   "created" (audit 2026-12-03). The name of a reference never copies personal data of the
 *   referenced record; a part that is a person (HISTORY_PERSON) deleted for good loses its name
 *   and personal values in the history (audit 2026-12-03, 2nd round #22, #24; 3rd round #34).
 * @note Admins: the author of an entry (and a reference to an admin) is his e-mail; it stays
 *   when his account is deleted - as on the rows of the audit log, for the accountability of the
 *   changes (legitimate interest, GDPR Art. 6(1)(f)); it goes away with the record (3rd round #38).
 *   The public is only "Veřejnost" - no name of a client is copied to the authors (data
 *   minimisation; who wrote what is on the record itself - decision of the 3rd round, #20).
 * @note `request_id` (Actor::requestId()) is the id of the request / queued job - the same id is
 *   on its audit log rows (AuditLog), so an entry links to its log row and the entries of one
 *   bulk action belong together.
 * @dependencies CoreRecordHistory, Actor, Authorship, Secrets, AppRegistry, HistoryType.
 */

namespace App\Support\History;

use App\Models\Core\CoreAttachment;
use App\Models\Core\CoreExternalLink;
use App\Models\Core\CoreRecordHistory;
use App\Models\Core\CoreRole;
use App\Models\User;
use App\Support\Apps\AppRegistry;
use App\Support\Audit\Actor;
use App\Support\Audit\Authorship;
use App\Support\Audit\Secrets;
use App\Support\Time\AppTime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class RecordHistory
{
    /** @description Events of an entry. */
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const DELETED = 'deleted';
    public const RESTORED = 'restored';
    public const ANONYMIZED = 'anonymized';

    /** @description Longest stored value (characters) - a longer one is cut and marked `truncated`. */
    public const MAX_VALUE_LENGTH = 10000;

    /** @description Attributes never in an entry (besides Authorship::COLUMNS and the untracked ones). */
    private const SKIPPED_ATTRIBUTES = ['id', 'created_at', 'updated_at', 'deleted_at'];

    /** @var int Running withoutRecording() blocks. */
    private static int $paused = 0;

    /** @var string|null Request whose creations are remembered (mergedIntoCreation()). */
    private static ?string $createdRequest = null;

    /** @var array<string, CoreRecordHistory> Entries "created" of the request, `type:id` => entry. */
    private static array $createdEntries = [];

    /** @var array<string, string|null> Names of referenced records of the request, `class:id` => name (referenceLabel()). */
    private static array $names = [];

    /** @var string|null Request whose names are kept. */
    private static ?string $namesRequest = null;

    /** @description Most names kept at once (a long-running worker starts again above it). */
    private const NAME_CACHE_SIZE = 2000;

    /**
     * @description Attributes naming a referenced record. An admin by his e-mail (`user_email`
     *   before `full_name`) - the same as he is shown as the author of a change (audit 2026-12-03
     *   3rd round #36).
     */
    private const NAME_ATTRIBUTES = [
        'name', 'title', 'label', 'subject', 'subject_name', 'client_name', 'user_email', 'full_name', 'order_number',
        'product_name', 'variant_name', 'role_name', 'code', 'sku', 'username', 'display_name', 'email',
    ];

    /** @var array<string, array{types: array<string, HistoryType>, apps: array<string, string>}> Registry per set of installed applications. */
    private static array $memo = [];

    /**
     * @description History types of the core: the accounts of the administration, the roles, the
     *   own external links of an admin; an attachment is a part of the record it is attached to.
     * @return array<string, HistoryType>
     */
    public static function coreTypes(): array
    {
        return [
            // the note of the administrators: only as in the detail (UserResource) - not to the account itself
            'user'               => HistoryType::record(User::class, 'core-administrators-view', self: true, restricted: ['internal_note' => 'core-administrators-view']),
            'core_role'          => HistoryType::record(CoreRole::class, 'core-administrators-view|core-administrators-create|core-administrators-update'),
            'core_external_link' => HistoryType::record(
                CoreExternalLink::class,
                'core-external-links-view',
                fn ($query, Request $request) => $query->where('user_id', $request->user()->id),
            ),
            'core_attachment'    => HistoryType::part(CoreAttachment::class),
        ];
    }

    /**
     * @description Every history type - the core and the installed applications.
     * @return array<string, HistoryType> type => definition
     */
    public static function types(): array
    {
        return self::registry()['types'];
    }

    /**
     * @description Application whose type it is (its audit log has the rows of the entries).
     * @param string $type History type.
     * @return string|null `core` or the id of the application, null = unknown type.
     */
    public static function appOf(string $type): ?string
    {
        return self::registry()['apps'][$type] ?? null;
    }

    /**
     * @description History type of a model class.
     * @param string $class Model class.
     * @return string|null
     */
    public static function typeOf(string $class): ?string
    {
        foreach (self::types() as $type => $definition) {
            if ($definition->model === $class) {
                return $type;
            }
        }

        return null;
    }

    /**
     * @description Writes an entry of a model event (HasHistory). Nothing when recording is
     *   paused, the model is not a history type, a part has no record, or an update changed
     *   nothing tracked.
     * @param Model $model The changed model.
     * @param string $event One of the events.
     * @param array<int, array<string, mixed>>|null $changes Changes (null = taken from the model).
     * @return void
     */
    public static function record(Model $model, string $event, ?array $changes = null): void
    {
        // a changed record is named anew when referenced later in the request (3rd round #37)
        unset(self::$names[$model::class . ':' . $model->getKey()]);
        if (self::$paused > 0 || ($type = self::typeOf($model::class)) === null) {
            return;
        }
        $parent = null;
        if (!self::types()[$type]->record) {
            $parent = self::parentOf($model);
            if ($parent === null) {
                return;
            }
        }
        $changes ??= self::changesOf($model, $event);
        if ($event === self::UPDATED && $changes === []) {
            return;
        }
        $actor = app(Actor::class)->current();
        $requestId = app(Actor::class)->requestId();
        if ($event === self::UPDATED && self::mergedIntoCreation($type, $model->getKey(), $requestId, $changes)) {
            return;
        }

        $entry = CoreRecordHistory::create([
            'record_type'  => $type,
            'record_id'    => $model->getKey(),
            'record_label' => $parent !== null ? self::labelOf($model) : null,
            'parent_type'  => $parent[0] ?? null,
            'parent_id'    => $parent[1] ?? null,
            'event'        => $event,
            'changes'      => $changes,
            'actor_type'   => $actor['type'],
            'actor_label'  => $actor['label'],
            'actor_id'     => $actor['id'],
            'request_id'   => $requestId,
        ]);
        if ($event === self::CREATED && $requestId !== null) {
            self::rememberCreation($requestId, $type, $model->getKey(), $entry);
        }
    }

    /**
     * @description A change of a record in the same request that created it (its categories, a
     *   recount of its stock, the role of a new account) goes into the entry "created" - one entry
     *   instead of a creation followed by changes nobody made (audit 2026-12-03 #13).
     * @param string $type History type.
     * @param mixed $id Id of the record.
     * @param string|null $requestId Current request / job.
     * @param array<int, array<string, mixed>> $changes The changes.
     * @return bool Merged (no entry of its own).
     */
    private static function mergedIntoCreation(string $type, mixed $id, ?string $requestId, array $changes): bool
    {
        $entry = $requestId !== null && self::$createdRequest === $requestId ? (self::$createdEntries["{$type}:{$id}"] ?? null) : null;
        if ($entry === null) {
            return false;
        }
        $values = [];
        foreach ($entry->changes ?? [] as $change) {
            $values[$change['field']] = $change;
        }
        foreach ($changes as $change) {
            unset($change['old'], $change['old_label']);
            $empty = !($change['hidden'] ?? false) && (($change['new'] ?? null) === null || ($change['new'] ?? null) === '' || ($change['new'] ?? null) === []);
            if ($empty) {
                unset($values[$change['field']]);
            } else {
                $values[$change['field']] = $change;
            }
        }
        $entry->changes = array_values($values);
        $entry->save();

        return true;
    }

    /**
     * @description Remembers the entry "created" of a record for the rest of its request (only of
     *   the current request - a long-running worker keeps nothing of the previous ones).
     * @param string $requestId Current request / job.
     * @param string $type History type.
     * @param mixed $id Id of the record.
     * @param CoreRecordHistory $entry The entry.
     * @return void
     */
    private static function rememberCreation(string $requestId, string $type, mixed $id, CoreRecordHistory $entry): void
    {
        if (self::$createdRequest !== $requestId) {
            self::$createdRequest = $requestId;
            self::$createdEntries = [];
        }
        self::$createdEntries["{$type}:{$id}"] = $entry;
    }

    /**
     * @description Writes the change of a relation that is not an attribute (roles of an account,
     *   permissions of a role, categories of a product) - one field with the old and new list.
     * @param Model $model The record.
     * @param string $field Name of the relation (label of the field in the admin).
     * @param array<int, string> $old Names before.
     * @param array<int, string> $new Names after.
     * @return void Nothing when the lists are the same.
     */
    public static function noteRelation(Model $model, string $field, array $old, array $new): void
    {
        sort($old);
        sort($new);
        if ($old === $new) {
            return;
        }
        self::record($model, self::UPDATED, [['field' => $field, 'old' => array_values($old), 'new' => array_values($new)]]);
    }

    /**
     * @description A model was deleted: a soft delete and the removed part of a record are entries
     *   (a part once - not again when its trash is emptied); a record deleted for good takes its
     *   whole history with it (forget()).
     * @param Model $model The deleted model.
     * @return void
     */
    public static function deleted(Model $model): void
    {
        if (($type = self::typeOf($model::class)) === null) {
            return;
        }
        $soft = method_exists($model, 'isForceDeleting') && !$model->isForceDeleting();
        if (!self::types()[$type]->record) {
            if ($soft || !method_exists($model, 'trashed') || !$model->trashed()) {
                self::record($model, self::DELETED);
            }
            if (!$soft) {
                self::scrubPart($type, $model);
            }
            return;
        }
        $soft ? self::record($model, self::DELETED) : self::forget($model);
    }

    /**
     * @description A part that is a person (`HISTORY_PERSON`, a client account of a project) deleted
     *   for good: its entries stay in the history of its record, but without its name and with
     *   its personal values (`AUDIT_MASKED`) only as "changed" - the person has gone, the record
     *   may live for years (audit 2026-12-03 #24). Other parts (an attachment) keep their name
     *   like the rest of the history - it goes away with the record (3rd round #34).
     * @param string $type History type of the part.
     * @param Model $model The deleted part.
     * @return void Nothing for a part that is not a person.
     */
    private static function scrubPart(string $type, Model $model): void
    {
        if (!defined($model::class . '::HISTORY_PERSON') || $model::HISTORY_PERSON !== true || !defined($model::class . '::AUDIT_MASKED')) {
            return;
        }
        $personal = $model::AUDIT_MASKED;
        CoreRecordHistory::query()->where('record_type', $type)->where('record_id', $model->getKey())->get()
            ->each(function (CoreRecordHistory $entry) use ($personal) {
                $entry->record_label = null;
                $entry->changes = array_map(
                    fn (array $change) => in_array($change['field'], $personal, true) ? ['field' => $change['field'], 'hidden' => true] : $change,
                    $entry->changes ?? []
                );
                $entry->save();
            });
    }

    /**
     * @description Takes the values of some fields out of the history of a record (an erasure that keeps the record): the
     *   entries stay, the fields are there only as "changed".
     * @param Model $model The record.
     * @param array<int, string> $fields Names of the fields.
     * @return void
     */
    public static function hideFields(Model $model, array $fields): void
    {
        $type = self::typeOf($model::class);
        if ($type === null) {
            return;
        }
        CoreRecordHistory::query()->where('record_type', $type)->where('record_id', $model->getKey())->get()
            ->each(function (CoreRecordHistory $entry) use ($fields) {
                $entry->changes = array_map(
                    fn (array $change) => in_array($change['field'], $fields, true) ? ['field' => $change['field'], 'hidden' => true] : $change,
                    $entry->changes ?? []
                );
                $entry->save();
            });
    }

    /**
     * @description Removes the whole history of a record - its own entries and those of its parts.
     * @param Model $model The record.
     * @return void
     */
    public static function forget(Model $model): void
    {
        $type = self::typeOf($model::class);
        if ($type === null) {
            return;
        }
        CoreRecordHistory::query()
            ->where(fn ($q) => $q->where('record_type', $type)->where('record_id', $model->getKey()))
            ->orWhere(fn ($q) => $q->where('parent_type', $type)->where('parent_id', $model->getKey()))
            ->delete();
    }

    /**
     * @description Runs code without writing entries (e.g. an anonymisation - the old personal
     *   values must not land in the history).
     * @param callable $callback Code to run.
     * @return mixed What the callback returned.
     */
    public static function withoutRecording(callable $callback): mixed
    {
        self::$paused++;
        try {
            return $callback();
        } finally {
            self::$paused--;
        }
    }

    /**
     * @description The record a part belongs to (HasHistory::historyParent()).
     * @param Model $model A part of a record.
     * @return array{0: string, 1: int}|null [history type, id] - null when it has no record of history.
     */
    private static function parentOf(Model $model): ?array
    {
        $parent = method_exists($model, 'historyParent') ? $model->historyParent() : null;
        if (!is_array($parent) || ($parent[1] ?? null) === null) {
            return null;
        }
        $type = self::typeOf($parent[0]);

        return $type !== null && self::types()[$type]->record ? [$type, (int) $parent[1]] : null;
    }

    /**
     * @description Name of a part in the history of its record (HasHistory::historyLabel()).
     * @param Model $model A part of a record.
     * @return string|null
     */
    private static function labelOf(Model $model): ?string
    {
        $label = method_exists($model, 'historyLabel') ? $model->historyLabel() : null;

        return $label === null || $label === '' ? null : mb_substr($label, 0, 255);
    }

    /**
     * @description Changed fields of a model event: an update `old → new` of the changed
     *   attributes, a creation every given one, the empty ones as null (`new`; 2026-12-03),
     *   other events none.
     * @param Model $model The model.
     * @param string $event Event.
     * @return array<int, array<string, mixed>> `{field, old?, new?, hidden?, truncated?}`
     */
    private static function changesOf(Model $model, string $event): array
    {
        if ($event === self::UPDATED) {
            $previous = $model->getPrevious();
            $values = $model->getChanges();
        } elseif ($event === self::CREATED) {
            // every value the record was created with, the empty ones too (a note left empty -
            // "null" in the initial values); attributes not given at all are not known here
            // (the database default) and are left out
            $previous = [];
            $values = array_map(fn ($value) => $value === '' ? null : $value, $model->getAttributes());
        } else {
            return [];
        }

        $changes = [];
        foreach ($values as $field => $value) {
            if (self::skipped($model, $field)) {
                continue;
            }
            if (self::secret($model, $field)) {
                $changes[] = ['field' => $field, 'hidden' => true];
                continue;
            }
            $change = ['field' => $field];
            if ($event === self::UPDATED) {
                $change += self::value($model, $field, $previous[$field] ?? null, 'old');
                $change += self::referenceLabel($model, $field, $previous[$field] ?? null, 'old_label');
            }
            $changes[] = $change + self::value($model, $field, $value, 'new') + self::referenceLabel($model, $field, $value, 'new_label');
        }

        return $changes;
    }

    /**
     * @description Is the attribute left out (timestamps, the author, untracked)?
     * @param Model $model The model.
     * @param string $field Attribute.
     * @return bool
     */
    private static function skipped(Model $model, string $field): bool
    {
        $untracked = method_exists($model, 'untrackedAttributes') ? $model->untrackedAttributes() : [];

        $technical = defined($model::class . '::HISTORY_SKIPPED') ? $model::HISTORY_SKIPPED : [];

        return in_array($field, self::SKIPPED_ATTRIBUTES, true)
            || in_array($field, Authorship::COLUMNS, true)
            || in_array($field, $untracked, true)
            || in_array($field, $technical, true);
    }

    /**
     * @description Name of the record a reference points to (`category_id` → "Svítidla"), kept with
     *   the id so the history reads without numbers (audit 2026-12-03 #6). Only a public relation
     *   of the model named after the field (`supplier_id` → supplier()) declared as BelongsTo with
     *   that foreign key - nothing else of the model is called. Also a record in the trash.
     * @param Model $model The model.
     * @param string $field Attribute.
     * @param mixed $value Id.
     * @param string $key `old_label` | `new_label`.
     * @return array<string, string> `[key => name]`, empty when there is none.
     */
    private static function referenceLabel(Model $model, string $field, mixed $value, string $key): array
    {
        if ($value === null || $value === '' || !str_ends_with($field, '_id')) {
            return [];
        }
        $method = Str::camel(substr($field, 0, -3));
        if (!method_exists($model, $method)) {
            return [];
        }
        $reflection = new \ReflectionMethod($model, $method);
        $returns = $reflection->getReturnType();
        if (!$reflection->isPublic() || $reflection->isStatic() || $reflection->getNumberOfRequiredParameters() > 0
            || !$returns instanceof \ReflectionNamedType || !is_a($returns->getName(), BelongsTo::class, true)) {
            return [];
        }
        $relation = $model->{$method}();
        if ($relation->getForeignKeyName() !== $field) {
            return [];
        }
        $class = $relation->getRelated()::class;
        $cacheKey = "{$class}:{$value}";
        $requestId = app(Actor::class)->requestId();
        if ($requestId === null || $requestId !== self::$namesRequest || count(self::$names) >= self::NAME_CACHE_SIZE) {
            // kept only within one request / job (a long-running worker never shows an old name)
            self::$namesRequest = $requestId;
            self::$names = [];
        }
        if (!array_key_exists($cacheKey, self::$names)) {
            // one query per referenced record and request (an import of many records - audit #29)
            $related = $relation->getRelated()->newQueryWithoutScopes()->whereKey($value)->first();
            self::$names[$cacheKey] = $related !== null ? self::nameOf($related) : null;
        }
        $name = self::$names[$cacheKey];

        return $name !== null ? [$key => mb_substr($name, 0, 255)] : [];
    }

    /**
     * @description Name of a referenced record: the first filled naming attribute that is not its
     *   personal data (`AUDIT_MASKED`) - a customer is only "#id" in the history of his order, so
     *   his anonymisation leaves no copy of his e-mail there (audit 2026-12-03 #22).
     * @param Model $model The record.
     * @return string|null
     */
    private static function nameOf(Model $model): ?string
    {
        $attributes = $model->getAttributes();
        $personal = defined($model::class . '::AUDIT_MASKED') ? $model::AUDIT_MASKED : [];
        foreach (array_diff(self::NAME_ATTRIBUTES, $personal) as $attribute) {
            $value = $attributes[$attribute] ?? null;
            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * @description Is the value secret (hidden attribute, a secret name, an encrypted / hashed cast)?
     * @param Model $model The model.
     * @param string $field Attribute.
     * @return bool
     */
    private static function secret(Model $model, string $field): bool
    {
        return in_array($field, $model->getHidden(), true)
            || Secrets::isName($field)
            || Secrets::isCast((string) ($model->getCasts()[$field] ?? ''));
    }

    /**
     * @description Storable form of a raw value (as Eloquent keeps it - dates and enums are
     *   already text): a yes/no cast as true / false, a number as a number, a JSON cast decoded,
     *   a time (datetime cast) as ISO 8601 UTC with the offset - the browser shows it in its zone
     *   (issue #86), secrets inside a structured value masked (Secrets), text cut to MAX_VALUE_LENGTH.
     * @param Model $model The model.
     * @param string $field Attribute.
     * @param mixed $value Raw value (as in the database).
     * @param string $key `old` | `new`.
     * @return array<string, mixed> `[key => value]` (+ `truncated`).
     */
    private static function value(Model $model, string $field, mixed $value, string $key): array
    {
        $cast = strtolower((string) ($model->getCasts()[$field] ?? ''));
        if ($value !== null && $value !== '' && preg_match('/^(immutable_)?(datetime|timestamp)(:|$)/', $cast) === 1) {
            $value = AppTime::api($value instanceof \DateTimeInterface ? $value : (string) $value);
        } elseif ($value !== null) {
            $value = Secrets::maskJson($value);
            $value = match (true) {
                in_array($cast, ['bool', 'boolean'], true) => (bool) $value,
                in_array($cast, ['int', 'integer'], true) && is_numeric($value) => (int) $value,
                in_array($cast, ['array', 'json', 'object', 'collection'], true) && is_string($value) => json_decode($value, true) ?? $value,
                default => $value,
            };
        }
        if (is_string($value) && mb_strlen($value) > self::MAX_VALUE_LENGTH) {
            return [$key => mb_substr($value, 0, self::MAX_VALUE_LENGTH), 'truncated' => true];
        }
        if (is_array($value) && strlen((string) json_encode($value, JSON_UNESCAPED_UNICODE)) > self::MAX_VALUE_LENGTH) {
            return [$key => mb_substr((string) json_encode($value, JSON_UNESCAPED_UNICODE), 0, self::MAX_VALUE_LENGTH), 'truncated' => true];
        }

        return [$key => $value];
    }

    /**
     * @description Registry of the types for the installed applications (once per set).
     * @return array{types: array<string, HistoryType>, apps: array<string, string>}
     */
    private static function registry(): array
    {
        $installed = AppRegistry::installed();
        $key = implode('|', array_keys($installed));
        if (!isset(self::$memo[$key])) {
            $types = self::coreTypes();
            $apps = array_fill_keys(array_keys($types), 'core');
            foreach ($installed as $id => $app) {
                foreach ($app->historyModels() as $type => $definition) {
                    if (!isset($types[$type])) {
                        $types[$type] = $definition;
                        $apps[$type] = $id;
                    }
                }
            }
            self::$memo[$key] = ['types' => $types, 'apps' => $apps];
        }

        return self::$memo[$key];
    }
}
