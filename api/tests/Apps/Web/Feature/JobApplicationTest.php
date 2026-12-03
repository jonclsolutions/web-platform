<?php

/**
 * @file JobApplicationTest.php
 * @path api/tests/Apps/Web/Feature/JobApplicationTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the job applications (WebJobApplicationController): the public
 *   application form with a CV (validation, rate limit) and the admin list / edit (CV replaced)
 *   / delete / trash.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Web\Support\WebFixtures; Storage fake.
 */

namespace Tests\Apps\Web\Feature;

use App\Apps\Web\Models\WebJob;
use App\Apps\Web\Models\WebJobApplication;
use App\Apps\Web\Models\WebLog;
use Illuminate\Support\Facades\Storage;
use Tests\Apps\Web\Support\WebFixtures;
use Tests\TestCase;

/**
 * @description POST /api/job_applications and /api/web/job_applications.
 */
class JobApplicationTest extends TestCase
{
    use WebFixtures;

    /** @var string[] All job application permissions. */
    private const ALL = ['web-job-applications-view', 'web-job-applications-create', 'web-job-applications-update', 'web-job-applications-delete'];

    /**
     * @description Fake attachment disk.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        Storage::fake('public');
        $this->fakeCaptcha();
        // The open position of the public form (VP-24: the form sends its slug).
        WebJob::create(['slug' => 'developer', 'title_i18n' => ['cz' => 'Developer', 'en' => 'Developer EN'], 'is_active' => true]);
    }

    /**
     * @description A valid application form body with a CV.
     * @param array<string, mixed> $overrides Field overrides.
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Eva', 'last_name' => 'Kralova', 'email' => 'eva@example.com', 'job' => 'developer', 'lang' => 'en',
            'dataProcessingAgreement' => '1', 'cv_file' => $this->upload('cv.pdf'),
        ] + $this->captcha(), $overrides);
    }

    /**
     * @description The public form stores the application and its CV (folder web/cv_files).
     * @input POST /api/job_applications with cv.pdf.
     * @output 201 with the id only (no copy, no link to the CV - VP-23); the position is the Czech
     *   title of the job (VP-24); the consent kept with its time (VP-13); file stored; web log
     *   'create' naming the position only - no name in the description, no personal field or CV
     *   name in the context (GDPR).
     */
    public function test_public_application(): void
    {
        $response = $this->post('/api/job_applications', $this->payload(), ['Accept' => 'application/json'])->assertCreated();

        $application = WebJobApplication::sole();
        $this->assertSame(['data' => ['id' => $application->id]], $response->json());
        $this->assertSame(['Eva', 'Kralova', 'Developer'], [$application->first_name, $application->last_name, $application->position_name]);
        $this->assertNotNull($application->privacy_consent_at);
        $cv = $application->attachments->sole();
        $this->assertStringStartsWith('web/cv_files/', $cv->path);
        Storage::disk('private')->assertExists($cv->path);
        $this->assertWebLog('create', 'New job application for position: Developer');
        $log = WebLog::latest('id')->first();
        $this->assertStringNotContainsString('Kralova', $log->description);
        $this->assertSame([], array_values(array_intersect(array_keys($log->context_data), [...WebJobApplication::AUDIT_MASKED, 'cv_file'])));
    }

    /**
     * @description Validation (CV required with a safe type, consent required) and the
     *   per-IP rate limit of the public form.
     * @input POST without CV/consent; POST with cv.exe; 3 valid POSTs (other e-mails) then one more.
     * @output 422 "Please upload your CV." + consent; 422 CV type; the 6th request of the minute
     *   (the rejected ones count too) answers 429.
     */
    public function test_public_application_validation_and_rate_limit(): void
    {
        $this->postJson('/api/job_applications', ['first_name' => 'Eva'] + $this->captcha())->assertStatus(422)
            ->assertJsonPath('errors.cv_file.0', 'Please upload your CV.')->assertJsonValidationErrors(['dataProcessingAgreement', 'email', 'job']);
        $this->post('/api/job_applications', $this->payload(['cv_file' => $this->upload('cv.exe', 1, 'application/octet-stream')]), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.cv_file.0', 'Allowed formats for the CV are PDF, Word, images, or archives.');

        foreach (range(1, 3) as $i) {
            $this->post('/api/job_applications', $this->payload(['email' => "eva{$i}@example.com"]), ['Accept' => 'application/json'])->assertCreated();
        }
        $this->post('/api/job_applications', $this->payload(['email' => 'eva4@example.com']), ['Accept' => 'application/json'])->assertStatus(429);
    }

    /**
     * @description The position comes only from an open job (VP-24): a text from the browser, an
     *   unknown or a closed position is refused; the privacy policy version of the page's language
     *   is kept with the consent (VP-13).
     * @input position_name 'CEO' without job; job 'ceo'; the job closed; GDPR published in en; a
     *   valid application with lang en.
     * @output 422 job ×3; then 201 with the en version id.
     */
    public function test_public_application_takes_only_an_open_position(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->post('/api/job_applications', $this->payload(['job' => null, 'position_name' => 'CEO']), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors(['job']);
        $this->post('/api/job_applications', $this->payload(['job' => 'ceo']), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.job.0', 'The position is not open any more.');
        WebJob::where('slug', 'developer')->update(['is_active' => false]);
        $this->post('/api/job_applications', $this->payload(), ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['job']);
        $this->assertSame(0, WebJobApplication::count());

        WebJob::where('slug', 'developer')->update(['is_active' => true]);
        $en = $this->publishLegalDocument('gdpr', 'en');
        $this->post('/api/job_applications', $this->payload(), ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame($en->id, WebJobApplication::sole()->privacy_policy_version_id);
    }

    /**
     * @description The CV whitelist (WebApp::UPLOAD_JOB_APPLICATION) checks the name AND the
     *   content: an XML file and an HTML page named .pdf are refused.
     * @input POST with cv.xml (XML content); POST with cv.pdf that is an HTML page.
     * @output 422 cv_file twice, no application stored.
     */
    public function test_cv_type_is_checked_by_name_and_content(): void
    {
        foreach ([['cv.xml', '<?xml version="1.0"?><cv><name>Eva</name></cv>'], ['cv.pdf', self::HTML_XSS]] as [$name, $content]) {
            $this->post('/api/job_applications', $this->payload(['cv_file' => $this->uploadWithContent($name, $content)]), ['Accept' => 'application/json'])
                ->assertStatus(422)->assertJsonValidationErrors(['cv_file']);
        }
        $this->assertSame(0, \App\Apps\Web\Models\WebJobApplication::count());
    }

    /**
     * @description A database error answers 500.
     * @input job applications INSERT fails.
     * @output 500 "Creation failed.".
     */
    public function test_public_application_database_error(): void
    {
        $this->failOn('web_job_applications', 'INSERT');

        $this->post('/api/job_applications', $this->payload(), ['Accept' => 'application/json'])->assertStatus(500)->assertJson(['message' => 'Creation failed.']);
    }

    /**
     * @description Admin list: permission, search, filters, date, trash, export.
     * @input A (Eva / Developer / interview / yesterday), B (Jan / Designer), C trashed.
     * @output Each filter returns the expected application.
     */
    public function test_admin_index(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/web/job_applications')->assertStatus(403);

        $this->signIn($this->userWith(['web-job-applications-view']));
        $a = $this->jobApplication(['state' => 'interview']);
        $a->forceFill(['created_at' => now()->subDay()])->save();
        $b = $this->jobApplication(['first_name' => 'Jan', 'last_name' => 'Novy', 'email' => 'jan@x.cz', 'position_name' => 'Designer']);
        $this->jobApplication(['first_name' => 'Gone'])->delete();

        $ids = fn (string $q) => array_column($this->getJson("/api/web/job_applications?{$q}")->json('data'), 'id');
        $this->assertSame([$b->id, $a->id], $ids(''));
        $this->assertSame([$b->id], $ids('search=Design'));
        $this->assertSame([$a->id], $ids("id={$a->id}"));
        $this->assertSame([$a->id], $ids('state=inter'));
        $this->assertSame([$b->id], $ids('email=jan@'));
        $this->assertSame([$a->id], $ids('created_at=' . now()->subDay()->setTimezone(config('app.display_timezone'))->toDateString()));
        $this->assertSame(['Gone'], array_column($this->getJson('/api/web/job_applications?only_trashed=1')->json('data'), 'first_name'));
        $this->getJson('/api/web/job_applications?per_page=1')->assertJson(['meta' => ['total' => 2, 'last_page' => 2]]);
        $this->assertCount(2, $this->getJson('/api/web/job_applications?no_pagination=1')->json('data'));
    }

    /**
     * @description Admin create, detail, edit with the CV replaced (old file deleted), 404s,
     *   database errors.
     * @input Creator POST; application with cv old.pdf: GET; PUT {state, cv_file: new.pdf}; PUT {state: x};
     *        PUT /999; failing UPDATE.
     * @output 201; 200; 200 state 'selected', only new.pdf, log "State: selected"; 422; 404; 500.
     */
    public function test_admin_store_show_update(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $this->post('/api/web/job_applications', $this->payload(['position_name' => 'Developer']), ['Accept' => 'application/json'])->assertCreated();

        $application = $this->jobApplication();
        $this->attach($application, 'web/cv_files/old.pdf');
        $this->getJson("/api/web/job_applications/{$application->id}")->assertOk()->assertJsonCount(1, 'data.attachments');
        $this->getJson('/api/web/job_applications/999')->assertStatus(404);

        $this->post("/api/web/job_applications/{$application->id}", ['_method' => 'PUT', 'state' => 'selected', 'cv_file' => $this->upload('new.pdf')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.state', 'selected')->assertJsonPath('data.attachments.0.original_filename', 'new.pdf')->assertJsonCount(1, 'data.attachments');
        Storage::disk('private')->assertMissing('web/cv_files/old.pdf');
        $this->assertWebLog('update', 'State: selected');
        $this->putJson("/api/web/job_applications/{$application->id}", ['internal_note' => 'n'])->assertOk();
        $this->assertWebLog('update', 'State: unchanged');
        $this->putJson("/api/web/job_applications/{$application->id}", ['state' => 'hired'])->assertStatus(422);
        $this->putJson('/api/web/job_applications/999', ['state' => 'pool'])->assertStatus(404);

        $this->failOn('web_job_applications', 'UPDATE');
        $this->putJson("/api/web/job_applications/{$application->id}", ['state' => 'pool'])->assertStatus(500)->assertJson(['message' => 'Update failed.']);
    }

    /**
     * @description Delete (permanent removes the CV, also a legacy CV of the public disk), restore,
     *   empty trash, 404s, database errors.
     * @input A, B (CV + legacy cv_path), C (CV, trashed); actions in sequence; failures.
     * @output As expected; files deleted.
     */
    public function test_delete_restore_and_trash(): void
    {
        $this->signIn($this->userWith(self::ALL));
        [$a, $b, $c] = [$this->jobApplication(), $this->jobApplication(['cv_path' => 'cv_files/b-legacy.pdf']), $this->jobApplication()];
        Storage::disk('public')->put('cv_files/b-legacy.pdf', 'cv');
        $this->attach($b, 'web/cv_files/b.pdf');
        $this->attach($c, 'web/cv_files/c.pdf');

        $this->deleteJson("/api/web/job_applications/{$a->id}")->assertNoContent();
        $this->deleteJson("/api/web/job_applications/{$b->id}?force_delete=1")->assertNoContent();
        Storage::disk('private')->assertMissing('web/cv_files/b.pdf');
        Storage::disk('public')->assertMissing('cv_files/b-legacy.pdf');
        $this->deleteJson('/api/web/job_applications/999')->assertStatus(404);
        $this->postJson("/api/web/job_applications/{$a->id}/restore")->assertOk();
        $this->postJson('/api/web/job_applications/999/restore')->assertStatus(404);
        $c->delete();
        $this->deleteJson('/api/web/job_applications/force-delete-all')->assertNoContent();
        Storage::disk('private')->assertMissing('web/cv_files/c.pdf');
        $this->assertWebLog('force_delete_all', 'Count: 1');

        $d = $this->jobApplication();
        $d->delete();
        $this->failOn('web_job_applications', 'UPDATE');
        $this->deleteJson("/api/web/job_applications/{$a->id}")->assertStatus(500)->assertJson(['message' => 'Deletion failed.']);
        $this->postJson("/api/web/job_applications/{$d->id}/restore")->assertStatus(500)->assertJson(['message' => 'Restoration failed.']);
        $this->failOn('web_job_applications', 'DELETE');
        $this->deleteJson('/api/web/job_applications/force-delete-all')->assertStatus(500);
    }

    /**
     * @description Bulk delete: soft, permanent (CV files removed too), unknown ids skipped,
     *   validation, database error.
     * @input A, B (CV); bulk soft [A, 999]; bulk force [B + 60 unknown ids]; empty body; failing UPDATE.
     * @output {deleted 1, skipped 1, requested 2}; B and its CV gone, log with '...'; 422; 500.
     */
    public function test_bulk_delete(): void
    {
        $this->signIn($this->userWith(['web-job-applications-delete']));
        [$a, $b] = [$this->jobApplication(), $this->jobApplication()];
        $this->attach($b, 'web/cv_files/b.pdf');

        $this->postJson('/api/web/job_applications/bulk-delete', ['ids' => [$a->id, 999]])->assertOk()
            ->assertJson(['data' => ['deleted_count' => 1, 'skipped_count' => 1, 'requested' => 2]]);
        $this->assertSoftDeleted($a);
        $this->assertWebLog('soft_delete_bulk');
        $this->postJson('/api/web/job_applications/bulk-delete', ['ids' => array_merge([$b->id], range(4000, 4060)), 'force_delete' => true])
            ->assertOk()->assertJsonPath('data.deleted_count', 1);
        $this->assertNull(WebJobApplication::withTrashed()->find($b->id));
        Storage::disk('private')->assertMissing('web/cv_files/b.pdf');
        $this->assertWebLog('hard_delete_bulk', '...');
        $this->postJson('/api/web/job_applications/bulk-delete', [])->assertStatus(422);

        $c = $this->jobApplication();
        $this->failOn('web_job_applications', 'UPDATE');
        $this->postJson('/api/web/job_applications/bulk-delete', ['ids' => [$c->id]])->assertStatus(500)->assertJson(['message' => 'Bulk deletion failed.']);
    }
}
