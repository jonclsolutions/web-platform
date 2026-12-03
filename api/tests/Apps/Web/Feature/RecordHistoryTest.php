<?php

/**
 * @file RecordHistoryTest.php
 * @path api/tests/Apps/Web/Feature/RecordHistoryTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The history of records of the website (issue #82): a job application with its
 *   attachment and its change of state, read under the permission of its detail; a request from
 *   the website the same way; the initial values with the empty fields.
 * @dependencies
 * - Tests\TestCase, WebFixtures; the endpoint core/record-history/{type}/{id}.
 */

namespace Tests\Apps\Web\Feature;

use App\Support\Audit\Actor;
use Tests\Apps\Web\Support\WebFixtures;
use Tests\TestCase;

/**
 * @description Website records in the history.
 */
class RecordHistoryTest extends TestCase
{
    use WebFixtures;

    /**
     * @description A job application sent from the website (public) with a CV, its state changed
     *   by an admin; a request from the website.
     * @input An application created as the public with an attachment cv.pdf; state changed by an
     *   admin; GET its history with web-job-applications-view, with web-user-requests-view; the
     *   history of a request with web-user-requests-view.
     * @output state new → invited by the admin, the CV created by the public, the application
     *   created by the public; 403 with the other permission; the request readable.
     */
    public function test_job_application_and_request(): void
    {
        $actor = app(Actor::class);
        $application = $actor->runAs(Actor::of(Actor::PUBLIC), function () {
            $application = $this->jobApplication();
            $application->attachments()->create(['disk' => 'private', 'path' => 'x/cv.pdf', 'original_filename' => 'cv.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 1]);

            return $application;
        });
        $admin = $this->userWith(['web-job-applications-view']);
        $actor->runAs(Actor::ofUser($admin), fn () => $application->update(['state' => 'invited']));

        $this->signIn($admin);
        $entries = $this->getJson("/api/core/record-history/web_job_application/{$application->id}")->assertOk()->json('data');
        $this->assertSame([
            ['web_job_application', 'updated', $admin->user_email],
            ['core_attachment', 'created', 'public'],
            ['web_job_application', 'created', 'public'],
        ], array_map(fn ($entry) => [$entry['record']['type'], $entry['event'], $entry['actor']['label']], $entries));
        $this->assertSame([['field' => 'state', 'old' => 'new', 'new' => 'invited']], $entries[0]['changes']);
        $this->assertSame('cv.pdf', $entries[1]['record']['label']);

        $this->signIn($this->userWith(['web-user-requests-view']));
        $this->getJson("/api/core/record-history/web_job_application/{$application->id}")->assertForbidden();
        $request = $this->rawRequest();
        $this->getJson("/api/core/record-history/web_raw_request_commission/{$request->id}")->assertOk()->assertJsonPath('meta.log_app', 'web');
    }

    /**
     * @description The initial values list the fields left empty too ("null" in the history,
     *   2026-12-03): a request created in the administration without a phone and a note.
     * @input POST web/raw_request_commissions as an admin: phone '' (empty), note null, the rest filled.
     * @output The created entry has contact_phone and note with new null beside the filled values.
     */
    public function test_initial_values_include_the_empty_fields(): void
    {
        $this->signIn($this->userWith(['web-user-requests-create']));
        $id = $this->postJson('/api/web/raw_request_commissions', [
            'thema' => 'support', 'contact_email' => 'client@example.com', 'contact_phone' => '', 'note' => null,
            'order_description' => 'Please call me.', 'status' => 'in_progress', 'priority' => 'low',
        ])->assertCreated()->json('data.id');

        $created = \App\Models\Core\CoreRecordHistory::where('record_type', 'web_raw_request_commission')->where('record_id', $id)->sole();
        $values = array_column($created->changes, 'new', 'field');
        $this->assertArrayHasKey('contact_phone', $values);
        $this->assertNull($values['contact_phone']);
        $this->assertArrayHasKey('note', $values);
        $this->assertNull($values['note']);
        $this->assertSame('client@example.com', $values['contact_email']);
    }
}
