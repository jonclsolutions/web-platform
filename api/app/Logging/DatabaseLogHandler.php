<?php
/**
 * @file DatabaseLogHandler.php
 * @path app/Logging/DatabaseLogHandler.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Monolog handler of the `database` log channel: every application log record (by
 * default level info and higher - Log::info / warning / error, reported exceptions = HTTP 500,
 * failures of commands, jobs and e-mails) is also written to the core audit log (`core_logs`), so in
 * production the admin's Core → Logs is the one place to trace what happened. The file log stays as
 * a fallback.
 * @note Row: event_type = `log_<level>` (`log_error` with an exception), module `Application`,
 *   description = the message, context_data = {level, request {method, path, route, query keys},
 *   exception {class, message, code, file, line, trace (application frames)}, context (scrubbed)}.
 *   Keys naming a secret (password / token / secret / authorization / cookie) are removed, values
 *   are cut, the whole context is capped. The write never throws and never logs itself (a failing
 *   database must not hide the original error or loop).
 * @note Personal data (2026-11-30, audit LG-02): the values a database error quotes (the SQL with
 *   its bindings, a duplicate entry - QueryValues::strip()) and every e-mail address
 *   (an error of a mail quotes its recipient) are replaced by `[masked]` in the description, the
 *   exception and the context.
 * @note Where (LG-07): a record of a request of an application (`api/<application>/…`) goes to the
 *   log of that application (AppRegistry::logModel()) - its viewers see its errors, the status of
 *   the applications counts them; so does a record of an Artisan command of an application
 *   (`php artisan <application>:…`, e.g. js-servers:alerts run by the scheduler); anything else
 *   (the core, other commands, queue jobs) to core_logs.
 * @dependencies core_logs table and the logs of the applications (AppRegistry), QueryValues,
 *   ModelChanges::MASK, Monolog 3.
 */

namespace App\Logging;

use App\Support\Apps\AppRegistry;
use App\Support\Audit\ModelChanges;
use App\Support\Audit\QueryValues;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\LogRecord;
use Throwable;

class DatabaseLogHandler extends AbstractProcessingHandler
{
    /** @description Module of the rows (Core → Logs filter). */
    public const MODULE = 'Application';

    /** @description Keys whose value is never stored (case-insensitive, also nested). */
    private const SECRET_KEY_PATTERN = '/password|token|secret|authorization|cookie|api[_-]?key/i';

    /** @description Longest stored context (JSON bytes) - the column is a TEXT. */
    private const CONTEXT_MAX_BYTES = 60000;

    /** @description An e-mail address in a text (masked - LG-02). */
    private const EMAIL_PATTERN = '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/';

    /** @description Application stack frames kept of an exception. */
    private const TRACE_FRAMES = 15;

    /** @var bool Guard against logging from inside a write (a failing insert logs again). */
    private static bool $writing = false;

    /**
     * @description Writes one log record to core_logs or the log of the application of the request.
     * @param LogRecord $record Monolog record.
     * @return void
     */
    protected function write(LogRecord $record): void
    {
        if (self::$writing) {
            return;
        }
        self::$writing = true;

        try {
            $context = $record->context;
            $exception = $context['exception'] ?? null;
            unset($context['exception']);
            $user = $this->user();
            $request = app()->runningInConsole() && !app()->runningUnitTests() ? null : request();

            $data = ['level' => strtolower($record->level->getName())];
            if ($request !== null) {
                $data['request'] = [
                    'method' => $request->method(),
                    'path'   => $request->path(),
                    'route'  => $request->route()?->uri(),
                    'query'  => array_keys($request->query()),
                ];
            } else {
                $data['console'] = implode(' ', array_slice($_SERVER['argv'] ?? [], 1, 4));
            }
            if ($exception instanceof Throwable) {
                $data['exception'] = $this->describeException($exception);
            }
            if ($context !== []) {
                $data['context'] = $this->scrub($context);
            }

            DB::table($this->table($request !== null ? $request->path() : self::commandPath()))->insert([
                'created_at'           => now(),
                'origin'               => $request?->ip() ?? 'console',
                'event_type'           => Str::limit('log_' . $data['level'], 50, ''),
                'module'               => self::MODULE,
                'description'          => Str::limit(self::masked($record->message !== '' ? $record->message : ($data['exception']['message'] ?? '-')), 990, '...'),
                'affected_entity_type' => null,
                'affected_entity_id'   => null,
                'user_id'              => $user?->id,
                'context_data'         => $this->encode($data),
                'user_id_plain'        => (string) ($user?->id ?? '0'),
                'user_plain'           => $user?->user_email ?? 'system',
            ]);
        } catch (Throwable) {
            // The database is not reachable / the table is missing: the file log has the record.
        } finally {
            self::$writing = false;
        }
    }

    /**
     * @description Signed-in user of the request, null in the console or when the guard fails.
     * @return \App\Models\User|null
     */
    private function user(): ?object
    {
        try {
            return Auth::guard('sanctum')->user() ?? Auth::user();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @description Class, message, code, origin and the application frames of an exception (and of
     *   its previous one).
     * @param Throwable $e Exception.
     * @return array<string, mixed>
     */
    private function describeException(Throwable $e): array
    {
        $frames = [];
        foreach ($e->getTrace() as $frame) {
            $file = $frame['file'] ?? '';
            if ($file === '' || str_contains($file, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $frames[] = $this->relative($file) . ':' . ($frame['line'] ?? 0) . ' ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
            if (count($frames) >= self::TRACE_FRAMES) {
                break;
            }
        }

        $described = [
            'class'   => $e::class,
            'message' => Str::limit(self::masked($e->getMessage()), 2000),
            'code'    => $e->getCode(),
            'file'    => $this->relative($e->getFile()) . ':' . $e->getLine(),
            'trace'   => $frames,
        ];
        if ($e->getPrevious() !== null) {
            $described['previous'] = $e->getPrevious()::class . ': ' . Str::limit(self::masked($e->getPrevious()->getMessage()), 500);
        }

        return $described;
    }

    /**
     * @description A text without personal data: the values quoted by a database error and every
     *   e-mail address replaced by `[masked]`.
     * @param string $text Message / value.
     * @return string
     */
    public static function masked(string $text): string
    {
        return (string) preg_replace(self::EMAIL_PATTERN, ModelChanges::MASK, QueryValues::strip($text));
    }

    /**
     * @description The Artisan command of this console process as a path of its application
     *   (`js-servers:alerts` → `js-servers/alerts`), null for anything else.
     * @return string|null
     */
    private static function commandPath(): ?string
    {
        $command = (string) ($_SERVER['argv'][1] ?? '');

        return preg_match('/^([a-z][a-z0-9-]*):[a-z0-9:-]+$/', $command, $match) ? $match[1] . '/' . substr($command, strlen($match[1]) + 1) : null;
    }

    /**
     * @description Table of a record: the log of the application whose API the request (or whose
     *   Artisan command) called, otherwise core_logs.
     * @param string|null $path Path of the request (`api/shop/orders`), of the command
     *   (`js-servers/alerts`), or null.
     * @return string
     */
    private function table(?string $path): string
    {
        $segment = $path !== null ? (explode('/', (string) preg_replace('#^api/#', '', $path))[0] ?? '') : '';
        try {
            $model = $segment !== '' ? AppRegistry::logModel($segment) : null;
            if (is_string($model) && class_exists($model)) {
                return (new $model())->getTable();
            }
        } catch (Throwable) {
            // The registry is not available (early boot): the core log.
        }

        return 'core_logs';
    }

    /**
     * @description Removes secret-looking keys (recursively) and cuts long values.
     * @param array<mixed> $data Context.
     * @return array<mixed>
     */
    private function scrub(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEY_PATTERN, $key)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = $this->scrub($value);
            } elseif (is_string($value)) {
                $data[$key] = Str::limit(self::masked($value), 2000);
            } elseif (is_object($value)) {
                $data[$key] = $value instanceof Throwable ? $value::class . ': ' . Str::limit(self::masked($value->getMessage()), 500) : $value::class;
            }
        }

        return $data;
    }

    /**
     * @description JSON of the context, replaced by a note when too large or not encodable.
     * @param array<mixed> $data Context.
     * @return string
     */
    private function encode(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($json === false || strlen($json) > self::CONTEXT_MAX_BYTES) {
            unset($data['context']);
            if (isset($data['exception'])) {
                $data['exception']['trace'] = array_slice($data['exception']['trace'], 0, 5);
            }
            $data['_truncated'] = true;
            $json = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        return $json;
    }

    /**
     * @description Path relative to the application root (no server paths in the admin).
     * @param string $path Absolute path.
     * @return string
     */
    private function relative(string $path): string
    {
        return ltrim(Str::after($path, base_path()), DIRECTORY_SEPARATOR);
    }
}
