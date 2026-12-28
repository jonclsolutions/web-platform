<?php

/**
 * @file HelpdeskPublicTest.php
 * @path api/tests/Apps/Helpdesk/Feature/HelpdeskPublicTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the public page of the Helpdesk (HelpdeskPublicController): the
 *   entry with the support code and with a link sent to a contact, what an entry may report about,
 *   when it ends, a report with attachments, its number, the refusals.
 * @dependencies Tests\TestCase, CommonFixtures (captcha()).
 */

namespace Tests\Apps\Helpdesk\Feature;

use App\Apps\Helpdesk\Mail\HelpdeskLinkMail;
use App\Apps\Helpdesk\HelpdeskApp;
use App\Apps\Helpdesk\Models\HelpdeskProject;
use App\Apps\Helpdesk\Models\HelpdeskSession;
use App\Apps\Helpdesk\Models\HelpdeskTicket;
use App\Apps\Helpdesk\Services\HelpdeskRetentionSource;
use App\Apps\Helpdesk\Support\HelpdeskCookie;
use App\Http\Middleware\PublicFormGuard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use App\Support\Apps\AppRegistry;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description /api/helpdesk/public.
 */
class HelpdeskPublicTest extends TestCase
{
    use CommonFixtures;

    private const URL = '/api/helpdesk/public';

    protected function setUp(): void
    {
        parent::setUp();
        // the codes are encrypted with APP_KEY (empty in the test environment)
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'app.frontend_url' => 'https://central.example']);
        $this->app->forgetInstance('encrypter');
        // the limits of the public forms are tested by the core
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->fakeCaptcha();
        Mail::fake();
        Storage::fake('private');
    }

    /**
     * @description A project with contacts.
     * @param string $name Name.
     * @param string[] $emails Addresses of the contacts.
     * @return HelpdeskProject
     */
    private function project(string $name = 'E-shop', array $emails = ['jana@firma.cz']): HelpdeskProject
    {
        $project = HelpdeskProject::create(['name' => $name, 'client' => 'Firma', 'type' => 'web', 'note' => 'interní']);
        $project->contacts()->createMany(array_map(fn (string $email) => ['name' => 'Jana Nová', 'email' => $email], $emails));

        return $project;
    }

    /**
     * @description Enters with a support code.
     * @param string $code Code.
     * @param string $email Address for the answer.
     * @return TestResponse
     */
    private function enter(string $code, string $email = 'kdokoli@firma.cz'): TestResponse
    {
        return $this->postJson(self::URL . '/code', ['code' => $code, 'email' => $email] + $this->captcha());
    }

    /**
     * @description Asks for a link and opens it.
     * @param string $email Address of a contact.
     * @return TestResponse
     */
    private function enterByMail(string $email = 'jana@firma.cz'): TestResponse
    {
        return $this->postJson(self::URL . '/open', ['token' => HelpdeskSession::newLink($email, 'cz')]);
    }

    /**
     * @description A request of an entry (its cookie of the answer).
     * @param TestResponse $entered Answer of the entry.
     * @param string $method Method.
     * @param string $path Path.
     * @param array<string, mixed> $body Body.
     * @return TestResponse
     */
    private function as(TestResponse $entered, string $method, string $path, array $body = []): TestResponse
    {
        $cookie = $entered->getCookie(HelpdeskCookie::NAME, false)->getValue();

        return $this->call($method, self::URL . $path, array_diff_key($body, ['attachments' => 1]), [HelpdeskCookie::NAME => $cookie],
            ['attachments' => $body['attachments'] ?? []], ['HTTP_ACCEPT' => 'application/json', 'HTTP_USER_AGENT' => 'Firefox Test']);
    }

    /**
     * @description A valid report.
     * @param array<string, mixed> $values Overrides.
     * @return array<string, mixed>
     */
    private function report(array $values = []): array
    {
        return array_merge(['type' => 'bug', 'impact' => 'limited', 'description' => 'Košík se po kliknutí nevyprázdní.', 'name' => 'Petr Malý', 'lang' => 'cz'], $values);
    }

    /**
     * @description The entry with the code: a session cookie for the public routes only, HttpOnly and
     *   SameSite=Strict; the answer names the project and nothing internal. A wrong code, the code of
     *   a closed project and a missing captcha are refused.
     * @input The code in small letters; JS-AAAA-AAAA; the code of a closed project; no captcha; an address with a diacritic.
     * @output 200 not verified; 422 CODE_UNKNOWN ×2 with the same message; 422 captcha_required; 422 email.
     */
    public function test_entry_with_the_code(): void
    {
        $project = $this->project();
        $entered = $this->enter(strtolower($project->support_code))->assertOk()
            ->assertExactJson(['data' => ['is_verified' => false, 'can_report' => true, 'has_general' => false, 'ticket' => null, 'email' => 'kdokoli@firma.cz', 'name' => '', 'place' => '', 'version' => '', 'projects' => [['id' => $project->public_id, 'name' => 'E-shop', 'type' => 'web']]]]);
        $cookie = $entered->getCookie(HelpdeskCookie::NAME, false);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame(['strict', '/api/helpdesk/public'], [$cookie->getSameSite(), $cookie->getPath()]);
        $this->assertSame(0, DB::table('helpdesk_sessions')->where('token_hash', $cookie->getValue())->count(), 'only the hash is stored');
        $this->as($entered, 'GET', '/session')->assertOk()->assertJsonPath('data.email', 'kdokoli@firma.cz');

        $wrong = $this->enter('JS-AAAA-AAAA')->assertStatus(422)->assertJsonPath('error_code', 'CODE_UNKNOWN')->getContent();
        $project->forceFill(['is_closed' => true])->save();
        $this->assertSame($wrong, $this->enter($project->support_code)->assertStatus(422)->getContent());
        $this->postJson(self::URL . '/code', ['code' => 'x', 'email' => 'a@b.cz'])->assertStatus(422)->assertJsonPath('captcha_required', true);
        $this->enter($project->support_code, 'jána@firma.cz')->assertStatus(422)->assertJsonValidationErrors('email');
    }

    /**
     * @description The link: the same answer for a known and an unknown address, an e-mail only to the
     *   contact of an open project, with the token after `#`; it opens once and not after 15 minutes.
     * @input A contact (capital letters), an unknown address, a contact of a closed project, the honeypot;
     *   the link opened twice; another one after 16 minutes; nonsense.
     * @output 202 with the same body ×3, 204; one e-mail; 200 verified with the name, then 422
     *   LINK_INVALID ×3.
     */
    public function test_entry_with_a_link(): void
    {
        $this->project();
        $this->project('Starý', ['stary@firma.cz'])->forceFill(['is_closed' => true])->save();
        $ask = fn (string $email, array $extra = []) => $this->postJson(self::URL . '/link', ['email' => $email, 'lang' => 'en'] + $extra + $this->captcha());

        $known = $ask('Jana@Firma.cz')->assertStatus(202)->getContent();
        foreach (['nikdo@firma.cz', 'stary@firma.cz'] as $email) {
            $this->assertSame($known, $ask($email)->assertStatus(202)->getContent());
        }
        $ask('jana@firma.cz', [PublicFormGuard::HONEYPOT_FIELD => 'bot'])->assertNoContent();
        Mail::assertQueuedCount(1);
        $url = '';
        Mail::assertQueued(HelpdeskLinkMail::class, function (HelpdeskLinkMail $mail) use (&$url) {
            $html = $mail->render();
            $url = preg_match('~https://central\.example/en/helpdesk#([0-9a-f]{64})~', $html, $match) ? $match[1] : '';

            return $mail->hasTo('jana@firma.cz') && $mail->envelope()->subject === 'Link to the helpdesk';
        });
        $this->assertNotSame('', $url);
        $this->assertSame(0, DB::table('helpdesk_sessions')->where('link_hash', $url)->count(), 'only the hash is stored');

        $open = fn (string $token) => $this->postJson(self::URL . '/open', ['token' => $token]);
        $open($url)->assertOk()->assertJsonPath('data.is_verified', true)->assertJsonPath('data.name', 'Jana Nová');
        $open($url)->assertStatus(422)->assertJsonPath('error_code', 'LINK_INVALID');
        $late = HelpdeskSession::newLink('jana@firma.cz', 'cz');
        $this->travel(16)->minutes();
        $open($late)->assertStatus(422);
        $open('nonsense')->assertStatus(422)->assertJsonPath('error_code', 'LINK_INVALID');
    }

    /**
     * @description An entry ends: without / with a wrong cookie, after leaving, after 8 hours, with a
     *   new support code, a closed project, a removed contact. Expired rows are removed by the clean-up.
     * @input Each case; the clean-up after the expiry.
     * @output 401 in every case; the other project of a contact keeps the entry; no expired row left.
     */
    public function test_when_an_entry_ends(): void
    {
        $this->getJson(self::URL . '/session')->assertStatus(401);
        $this->postJson(self::URL . '/tickets', $this->report())->assertStatus(401);
        $this->call('GET', self::URL . '/session', [], [HelpdeskCookie::NAME => str_repeat('a', 64)], [], ['HTTP_ACCEPT' => 'application/json'])->assertStatus(401);

        $first = $this->project();
        $second = $this->project('Aplikace');
        $contact = $this->enterByMail();
        $this->as($contact, 'GET', '/session')->assertOk()->assertJsonCount(2, 'data.projects');
        $first->forceFill(['is_closed' => true])->save();
        $this->as($contact, 'GET', '/session')->assertOk()->assertJsonCount(1, 'data.projects');
        $second->contacts()->delete();
        $this->as($contact, 'GET', '/session')->assertStatus(401);

        $code = $this->enter($second->support_code);
        $this->travel(2)->seconds();
        $this->as($code, 'GET', '/session')->assertOk();
        $second->renewSupportCode();
        $second->save();
        $this->as($code, 'GET', '/session')->assertStatus(401);

        $left = $this->enter($second->support_code);
        $this->as($left, 'DELETE', '/session')->assertNoContent();
        $this->as($left, 'GET', '/session')->assertStatus(401);

        $expired = $this->enter($second->support_code);
        $this->travel(HelpdeskSession::SESSION_MINUTES + 1)->minutes();
        $this->as($expired, 'GET', '/session')->assertStatus(401);
        (new HelpdeskRetentionSource())->cleanUp();
        $this->assertSame(0, HelpdeskSession::count());
    }

    /**
     * @description A report with the code: its project whatever the form sent, not verified, the
     *   address of the entry, the browser, the attachments on the private disk; numbers go up; an
     *   idea has no impact.
     * @input A bug with a PNG and a PDF and a foreign project / address / status in the body; an idea with an impact.
     * @output 201 HD-<year>-0001 and -0002; the stored values; 2 attachments; impact null.
     */
    public function test_report_with_the_code(): void
    {
        $project = $this->project();
        $other = $this->project('Cizí');
        $entered = $this->enter($project->support_code);
        $year = now()->year;

        $this->as($entered, 'POST', '/tickets', $this->report([
            'project' => $other->public_id, 'email' => 'x@y.cz', 'reporter_email' => 'x@y.cz', 'status' => 'resolved', 'is_verified' => '1', 'place' => '/kosik', 'happened' => 'dnes ráno', 'version' => '1.2',
            'attachments' => [UploadedFile::fake()->image('snimek.png'), UploadedFile::fake()->createWithContent('popis.pdf', "%PDF-1.4\n%%EOF")],
        ]))->assertCreated()->assertExactJson(['data' => ['number' => "HD-{$year}-0001"]]);

        $ticket = HelpdeskTicket::with('attachments')->sole();
        $this->assertSame([$project->id, 'code', false, 'bug', 'limited', 'new', 'Petr Malý', 'kdokoli@firma.cz', '/kosik', 'dnes ráno', '1.2', 'Firefox Test', 'cz'],
            [$ticket->project_id, $ticket->source, $ticket->is_verified, $ticket->type, $ticket->impact, $ticket->status, $ticket->reporter_name, $ticket->reporter_email, $ticket->place, $ticket->happened, $ticket->version, $ticket->browser, $ticket->lang]);
        $this->assertCount(2, $ticket->attachments);
        Storage::disk('private')->assertExists($ticket->attachments[0]->path);

        $this->as($entered, 'POST', '/tickets', $this->report(['type' => 'idea', 'impact' => 'blocked']))->assertCreated()->assertJsonPath('data.number', "HD-{$year}-0002");
        $this->assertNull(HelpdeskTicket::latest('id')->first()->impact);
        HelpdeskTicket::query()->latest('id')->first()->update(['number' => "HD-{$year}-9999"]);
        HelpdeskTicket::create(['number' => "HD-{$year}-10000"] + HelpdeskTicket::first()->only((new HelpdeskTicket())->getFillable()));
        $this->assertSame("HD-{$year}-10001", HelpdeskTicket::nextNumber());
    }

    /**
     * @description A contact reports about one of his projects or sends a general question; another
     *   project is refused.
     * @input His project, no project, a project of somebody else.
     * @output 201 verified; 201 without a project; 422 project and nothing stored.
     */
    public function test_report_of_a_contact(): void
    {
        $mine = $this->project();
        $foreign = $this->project('Cizí', ['jiny@firma.cz']);
        $entered = $this->enterByMail();

        $this->as($entered, 'POST', '/tickets', $this->report(['project' => $mine->public_id]))->assertCreated();
        $this->as($entered, 'POST', '/tickets', $this->report(['type' => 'question', 'impact' => '']))->assertCreated();
        $this->as($entered, 'POST', '/tickets', $this->report(['project' => $foreign->public_id]))->assertStatus(422)->assertJsonValidationErrors('project');
        $this->assertSame([[$mine->id, true, 'jana@firma.cz'], [null, true, 'jana@firma.cz']],
            HelpdeskTicket::orderBy('id')->get()->map(fn (HelpdeskTicket $t) => [$t->project_id, $t->is_verified, $t->reporter_email])->all());
    }

    /**
     * @description Wrong values of a report are refused with their field, nothing is stored.
     * @input Each wrong value alone: the kind, a bug without an impact, a short / long description, no
     *   name, 6 files, an HTML file, a script named .png, a file over 10 MB.
     * @output 422 with an error of the field; no ticket, no file.
     */
    public function test_validation_of_a_report(): void
    {
        $entered = $this->enter($this->project()->support_code);
        $image = fn () => UploadedFile::fake()->image('a.png');
        $wrong = [
            'type' => ['type' => 'x'], 'impact' => ['impact' => ''], 'description' => ['description' => 'krátké'], 'description ' => ['description' => str_repeat('a', 5001)],
            'name' => ['name' => ''], 'attachments' => ['attachments' => array_map($image, range(1, 6))],
            'attachments.0' => ['attachments' => [$this->uploadWithContent('a.html', '<script>1</script>')]],
            'attachments.0 ' => ['attachments' => [$this->uploadWithContent('a.png', '<?php echo 1;')]],
            'attachments.0  ' => ['attachments' => [UploadedFile::fake()->create('a.pdf', 10241, 'application/pdf')]],
        ];
        foreach ($wrong as $field => $values) {
            $this->as($entered, 'POST', '/tickets', $this->report($values))->assertStatus(422)->assertJsonValidationErrors(trim($field));
        }
        $this->assertSame(0, HelpdeskTicket::count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    /**
     * @description A project with a report cannot be deleted (it is closed).
     * @input DELETE of the project as its manager, the password confirmed.
     * @output 409 PROJECT_HAS_TICKETS; the project and the report stay.
     */
    public function test_a_project_with_reports_stays(): void
    {
        $project = $this->project();
        $this->as($this->enter($project->support_code), 'POST', '/tickets', $this->report())->assertCreated();
        $this->signIn($this->userWith(['helpdesk-projects-manage']));
        $this->confirmPassword("helpdesk-delete:{$project->id}");
        $this->deleteJson("/api/helpdesk/projects/{$project->id}")->assertStatus(409)->assertJsonPath('error_code', 'PROJECT_HAS_TICKETS');
        $this->assertSame([1, 1], [HelpdeskProject::count(), HelpdeskTicket::count()]);
    }

    /**
     * @description SECURITY: a mail server that fails must not tell that the address is known.
     * @input A link for a known and an unknown address while the sending throws.
     * @output 202 with the same answer.
     */
    public function test_a_failing_mail_does_not_reveal_the_address(): void
    {
        $this->project();
        $this->fakeCaptcha();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP down'));
        $answers = array_map(fn (string $email) => $this->postJson(self::URL . '/link', ['email' => $email] + $this->captcha())->assertStatus(202)->json(), ['jana@firma.cz', 'nikdo@firma.cz']);
        $this->assertSame($answers[0], $answers[1]);
    }

    /**
     * @description The footer of the public web gets the link while the Helpdesk runs here.
     * @input AppRegistry with and without the Helpdesk.
     * @output /helpdesk with cz / en texts; none.
     */
    public function test_link_for_the_footer(): void
    {
        $this->assertSame([['path' => '/helpdesk', 'label_i18n' => ['cz' => 'Nahlásit chybu', 'en' => 'Report a problem']]], AppRegistry::supportLinks());
        config(['apps.enabled.helpdesk' => false]);
        $this->assertSame([], AppRegistry::supportLinks());
    }

    /**
     * @description Page Applications: the Helpdesk has a public part that is always on.
     * @input Its availability; the status of the applications for a sysadmin.
     * @output Active without a text; health ok, active true.
     */
    public function test_is_shown_as_on(): void
    {
        $state = (new HelpdeskApp())->availability();
        $this->assertSame([true, null], [$state->active, $state->message]);
        $this->signIn($this->sysadmin());
        $row = collect($this->getJson('/api/core/apps/status')->assertOk()->json('data'))->firstWhere('id', 'helpdesk');
        $this->assertSame(['ok', true], [$row['health'], $row['active']]);
    }
}
