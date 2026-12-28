<?php

/**
 * @file ProjectApiTest.php
 * @path api/tests/Apps/Helpdesk/Feature/ProjectApiTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the projects of the Helpdesk (ProjectController): access, create /
 *   save with the contacts, the filters of the list, the support code, the key of the button shown
 *   once, closing, deletion, the validation, and that no code, key or contact gets into the log or
 *   the history.
 * @dependencies Tests\TestCase, InteractsWithAccounts (confirmPassword()).
 */

namespace Tests\Apps\Helpdesk\Feature;

use App\Apps\Helpdesk\Models\HelpdeskContact;
use App\Apps\Helpdesk\Models\HelpdeskLog;
use App\Apps\Helpdesk\Models\HelpdeskProject;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * @description /api/helpdesk/projects.
 */
class ProjectApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // the codes and the keys are encrypted with APP_KEY (empty in the test environment)
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        $this->app->forgetInstance('encrypter');
    }

    /**
     * @description A request body of a project.
     * @param array<string, mixed> $values Overrides.
     * @return array<string, mixed>
     */
    private function body(array $values = []): array
    {
        return array_merge([
            'name' => 'E-shop Pekárna', 'client' => 'Pekárna U Mlýna s.r.o.', 'type' => 'web', 'domain' => ' Pekarna.CZ ',
            'note' => 'Volat dopoledne', 'contacts' => [['name' => 'Jana Nová', 'email' => 'Jana@Pekarna.cz']],
        ], $values);
    }

    /** @description Signs in the manager of the projects. */
    private function manager(): void
    {
        $this->signIn($this->userWith(['view-helpdesk', 'helpdesk-projects-view', 'helpdesk-projects-manage']));
    }

    /**
     * @description Every endpoint: signed out 401, without a permission 403; a reader reads (without
     *   the support code) and changes nothing.
     * @input The 9 endpoints as a guest, an account without a permission, a reader.
     * @output 401 ×9; 403 ×9; the reader 200 on the list and the detail without `support_code`,
     *   403 on the 7 changes.
     */
    public function test_access(): void
    {
        $project = HelpdeskProject::create(['name' => 'A', 'client' => 'B', 'type' => 'web']);
        $read = [['GET', 'projects'], ['GET', "projects/{$project->id}"]];
        $write = [['POST', 'projects'], ['PUT', "projects/{$project->id}"], ['POST', "projects/{$project->id}/code"], ['POST', "projects/{$project->id}/key"],
            ['DELETE', "projects/{$project->id}/key"], ['PUT', "projects/{$project->id}/closed"], ['DELETE', "projects/{$project->id}"]];
        $call = fn (array $endpoint) => $this->json($endpoint[0], "/api/helpdesk/{$endpoint[1]}", $this->body(['closed' => true]));

        foreach ([...$read, ...$write] as $endpoint) {
            $call($endpoint)->assertStatus(401);
        }
        $this->signIn($this->userWith(['view-helpdesk', 'helpdesk-view-logs']));
        foreach ([...$read, ...$write] as $endpoint) {
            $call($endpoint)->assertStatus(403);
        }
        $this->signIn($this->userWith(['helpdesk-projects-view']));
        $this->getJson('/api/helpdesk/projects')->assertOk()->assertJsonMissingPath('data.0.support_code');
        $this->getJson("/api/helpdesk/projects/{$project->id}")->assertOk()->assertJsonMissingPath('data.support_code');
        foreach ($write as $endpoint) {
            $call($endpoint)->assertStatus(403);
        }
        $this->assertSame(1, HelpdeskProject::count());
    }

    /**
     * @description A new project: the permanent id, a support code that finds it in any spelling,
     *   the domain and the addresses lower-cased, no key; saving changes the contacts as a whole and
     *   keeps the id and the code; a request without `contacts` keeps them; an unknown id is 404.
     * @input POST; PUT with one contact renamed and one added; PUT without contacts; GET 999.
     * @output 201 with hdp_…, JS-XXXX-XXXX, connection code; the contacts Eva, Jana N.; the same
     *   code; 404.
     */
    public function test_create_and_save(): void
    {
        $this->manager();
        $created = $this->postJson('/api/helpdesk/projects', $this->body(['public_id' => 'mine', 'support_code' => 'mine', 'is_closed' => true]))->assertCreated()->json('data');

        $this->assertMatchesRegularExpression('/^hdp_[0-9a-f]{24}$/', $created['public_id']);
        $this->assertMatchesRegularExpression('/^JS-[2-9A-HJKMNP-Z]{4}-[2-9A-HJKMNP-Z]{4}$/', $created['support_code']);
        $this->assertSame(['pekarna.cz', 'code', 'open'], [$created['domain'], $created['connection'], $created['status']]);
        $this->assertSame([['name' => 'Jana Nová', 'email' => 'jana@pekarna.cz']], $created['contacts']);
        foreach ([$created['support_code'], strtolower($created['support_code']), ' ' . str_replace('-', ' ', $created['support_code']), str_replace('-', '', substr($created['support_code'], 3))] as $typed) {
            $this->assertSame($created['id'], HelpdeskProject::ofSupportCode($typed)?->id, $typed);
        }
        $this->assertNull(HelpdeskProject::ofSupportCode('JS-AAAA-AAAA'));
        $this->assertNull(HelpdeskProject::ofSupportCode(''));

        $saved = $this->putJson("/api/helpdesk/projects/{$created['id']}", $this->body(['name' => 'Nový název', 'contacts' => [
            ['name' => 'Jana N.', 'email' => 'jana@pekarna.cz'], ['name' => 'Eva', 'email' => 'eva@pekarna.cz'],
        ]]))->assertOk()->json('data');
        $this->assertSame(['Nový název', $created['public_id'], $created['support_code']], [$saved['name'], $saved['public_id'], $saved['support_code']]);
        $this->assertSame(['Eva', 'Jana N.'], array_column($saved['contacts'], 'name'));

        $body = $this->body(['type' => 'mobile', 'domain' => '', 'note' => null]);
        unset($body['contacts']);
        $this->putJson("/api/helpdesk/projects/{$created['id']}", $body)->assertOk()->assertJsonCount(2, 'data.contacts')->assertJsonPath('data.domain', null);
        $this->getJson('/api/helpdesk/projects/999')->assertNotFound();
        $this->putJson('/api/helpdesk/projects/999', $this->body())->assertNotFound();
    }

    /**
     * @description Invalid values are refused with their field and nothing is stored.
     * @input Each wrong value alone: no name, a line break in the name, an unknown type, an address
     *   as the domain, a long note, a wrong e-mail, the same address twice, more than 20 contacts, a
     *   contact with a foreign key.
     * @output 422 with an error of the field; no project.
     */
    public function test_validation(): void
    {
        $this->manager();
        $contact = fn (string $email) => ['name' => 'A', 'email' => $email];
        $wrong = [
            'name' => ['name' => ''], 'name ' => ['name' => "A\nB"], 'client' => ['client' => ''], 'type' => ['type' => 'tablet'],
            'domain' => ['domain' => 'https://pekarna.cz/x'], 'note' => ['note' => str_repeat('a', 2001)],
            'contacts.0.email' => ['contacts' => [$contact('jana')]],
            'contacts.0.email  ' => ['contacts' => [$contact('jána@pekarna.cz')]],
            'contacts.0.email ' => ['contacts' => [$contact('a@b.cz'), $contact('A@b.cz')]],
            'contacts' => ['contacts' => array_map(fn (int $i) => $contact("a{$i}@b.cz"), range(1, 21))],
            'contacts.0' => ['contacts' => [$contact('a@b.cz') + ['project_id' => 5]]],
            'contacts.0 ' => ['contacts' => ['text']],
        ];
        foreach ($wrong as $field => $values) {
            $this->postJson('/api/helpdesk/projects', $this->body($values))->assertStatus(422)->assertJsonValidationErrors(trim($field));
        }
        $this->assertSame([0, 0], [HelpdeskProject::count(), HelpdeskContact::count()]);

        config(['helpdesk.max_projects' => 0]);
        $this->postJson('/api/helpdesk/projects', $this->body())->assertStatus(422)->assertJsonPath('error_code', 'PROJECT_LIMIT');
    }

    /**
     * @description The list: search over the name, client and domain (a wildcard is a plain
     *   character), the filters of the state and the connection, sorting by the name, the number of
     *   contacts.
     * @input Alfa (web, button, 2 contacts), Beta (mobile, closed).
     * @output Every query returns the expected project.
     */
    public function test_list(): void
    {
        $this->manager();
        $alfa = HelpdeskProject::create(['name' => 'Alfa', 'client' => 'Firma A', 'type' => 'web', 'domain' => 'alfa.cz']);
        $alfa->renewKey();
        $alfa->save();
        $alfa->contacts()->createMany([['name' => 'A', 'email' => 'a@a.cz'], ['name' => 'B', 'email' => 'b@a.cz']]);
        $beta = HelpdeskProject::create(['name' => 'Beta', 'client' => 'Firma B', 'type' => 'mobile']);
        $beta->forceFill(['is_closed' => true, 'closed_at' => now()])->save();
        $names = fn (string $query) => array_column($this->getJson("/api/helpdesk/projects?{$query}")->assertOk()->json('data'), 'name');
        $where = fn (string $field, string $value, string $op = 'eq') => 'conditions=' . urlencode((string) json_encode([['f' => $field, 'o' => $op, 'v' => $value]]));

        $this->assertSame(['Alfa', 'Beta'], $names('sort_by=name&sort_direction=asc'));
        $this->assertSame(['Beta'], $names('search=firma%20b'));
        $this->assertSame(['Alfa'], $names('search=alfa.cz'));
        $this->assertSame([], $names('search=%25'));
        $this->assertSame(['Beta'], $names($where('status', 'closed')));
        $this->assertSame(['Alfa'], $names($where('status', 'open')));
        $this->assertSame(['Alfa'], $names($where('connection', 'button')));
        $this->assertSame(['Beta'], $names($where('connection', 'code')));
        $this->assertSame(['Beta'], $names($where('type', 'mobile')));
        $this->getJson('/api/helpdesk/projects?search=alfa')->assertJsonPath('data.0.contacts_count', 2)->assertJsonMissingPath('data.0.contacts');
    }

    /**
     * @description The support code is replaced: the old one finds nothing, the new one the project,
     *   its id stays. A closed project is not found by its code; opened again it is.
     * @input POST code; PUT closed true, true again, false.
     * @output A different code; null for the old one; null while closed; one log row for each change.
     */
    public function test_new_code_and_closing(): void
    {
        $this->manager();
        $project = HelpdeskProject::create(['name' => 'A', 'client' => 'B', 'type' => 'web']);
        $old = $project->support_code;

        $new = $this->postJson("/api/helpdesk/projects/{$project->id}/code")->assertOk()->assertJsonPath('data.public_id', $project->public_id)->json('data.support_code');
        $this->assertNotSame($old, $new);
        $this->assertNull(HelpdeskProject::ofSupportCode($old));
        $this->assertSame($project->id, HelpdeskProject::ofSupportCode($new)?->id);

        $this->putJson("/api/helpdesk/projects/{$project->id}/closed", ['closed' => true])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->putJson("/api/helpdesk/projects/{$project->id}/closed", ['closed' => true])->assertOk();
        $this->assertNull(HelpdeskProject::ofSupportCode($new));
        $this->putJson("/api/helpdesk/projects/{$project->id}/closed", ['closed' => false])->assertOk()->assertJsonPath('data.closed_at', null);
        $this->assertSame($project->id, HelpdeskProject::ofSupportCode($new)?->id);
        $this->putJson("/api/helpdesk/projects/{$project->id}/closed", [])->assertStatus(422);
        $this->assertSame(['code_changed', 'project_closed', 'project_reopened'], HelpdeskLog::orderBy('id')->pluck('event_type')->all());
    }

    /**
     * @description The key of the button: the first one is made without a password and is only in
     *   that answer; a new one and its removal need the own password; the detail and the list never
     *   have it; it is unreadable in the database.
     * @input POST key; POST key without / with the confirmation; DELETE key without / with it.
     * @output A key of KEY_PATTERN with the id of the project; 403 PASSWORD_CONFIRMATION_REQUIRED;
     *   a different key; connection button, then code.
     */
    public function test_key_of_the_button(): void
    {
        $this->manager();
        $project = HelpdeskProject::create(['name' => 'A', 'client' => 'B', 'type' => 'web']);
        $url = "/api/helpdesk/projects/{$project->id}";

        $answer = $this->postJson("{$url}/key")->assertOk()->assertJsonPath('data.project.connection', 'button');
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $key = $answer->json('data.key');
        $this->assertSame(1, preg_match(HelpdeskProject::KEY_PATTERN, $key, $parts));
        $this->assertSame([$project->public_id, $project->fresh()->secret], [$parts[1], $parts[2]]);
        $this->assertStringNotContainsString($parts[2], (string) json_encode(DB::table('helpdesk_projects')->first()));
        foreach ([$url, '/api/helpdesk/projects'] as $read) {
            $this->assertStringNotContainsString($parts[2], $this->getJson($read)->assertOk()->getContent());
        }

        $this->postJson("{$url}/key")->assertStatus(403)->assertJsonPath('error_code', 'PASSWORD_CONFIRMATION_REQUIRED');
        $this->assertSame($parts[2], $project->fresh()->secret);
        $this->confirmPassword("helpdesk-key:{$project->id}");
        $this->assertNotSame($key, $this->postJson("{$url}/key")->assertOk()->json('data.key'));

        $this->deleteJson("{$url}/key")->assertStatus(403);
        $this->confirmPassword("helpdesk-key:{$project->id}");
        $this->deleteJson("{$url}/key")->assertOk()->assertJsonPath('data.connection', 'code')->assertJsonPath('data.key_changed_at', null);
        $this->assertNull($project->fresh()->secret);
    }

    /**
     * @description A deletion needs the own password and takes the contacts along; the log and the
     *   history of a project hold no code, key, contact or note of it.
     * @input A project created, given a new code and a key, saved; its history; DELETE without /
     *   with the confirmation.
     * @output 403, 204; no rows left; none of the values in helpdesk_logs and the history.
     */
    public function test_deletion_and_nothing_secret_left(): void
    {
        $this->manager();
        $created = $this->postJson('/api/helpdesk/projects', $this->body())->assertCreated()->json('data');
        $url = "/api/helpdesk/projects/{$created['id']}";
        $code = $this->postJson("{$url}/code")->json('data.support_code');
        $key = $this->postJson("{$url}/key")->json('data.key');
        $this->putJson($url, $this->body(['name' => 'Přejmenovaný']))->assertOk();

        $history = $this->getJson("/api/core/record-history/helpdesk_project/{$created['id']}")->assertOk()->getContent();
        $this->assertStringContainsString('support_code', $history);
        $logs = (string) json_encode(HelpdeskLog::all(), JSON_UNESCAPED_UNICODE);
        foreach ([$created['support_code'], $code, substr($key, -64)] as $secret) {
            $this->assertStringNotContainsString($secret, $history . $logs);
        }
        $this->assertStringNotContainsStringIgnoringCase('jana@pekarna.cz', $logs);
        $this->assertStringNotContainsString('Volat dopoledne', $logs);

        $this->deleteJson($url)->assertStatus(403)->assertJsonPath('error_code', 'PASSWORD_CONFIRMATION_REQUIRED');
        $this->confirmPassword("helpdesk-delete:{$created['id']}");
        $this->deleteJson($url)->assertNoContent();
        $this->assertSame([0, 0], [HelpdeskProject::count(), HelpdeskContact::count()]);
        $this->assertSame('project_deleted', HelpdeskLog::latest('id')->value('event_type'));
    }
}
