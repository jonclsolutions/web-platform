<?php

/**
 * @file DemoHelpdeskDataCommandTest.php
 * @path api/tests/Apps/Helpdesk/Feature/DemoHelpdeskDataCommandTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The demo data of the Helpdesk (`php artisan demo:helpdesk`): refused outside a local
 *   installation; marked projects with reports of every state, no e-mail; the same data on a second
 *   run; --remove deletes only the demo records.
 * @dependencies Tests\TestCase.
 */

namespace Tests\Apps\Helpdesk\Feature;

use App\Apps\Helpdesk\Models\HelpdeskContact;
use App\Apps\Helpdesk\Models\HelpdeskLog;
use App\Apps\Helpdesk\Models\HelpdeskMessage;
use App\Apps\Helpdesk\Models\HelpdeskProject;
use App\Apps\Helpdesk\Models\HelpdeskTicket;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * @description php artisan demo:helpdesk [--days] [--remove].
 */
class DemoHelpdeskDataCommandTest extends TestCase
{
    /** @description Freezes the clock; a key for the codes. */
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 10:00:00');
        Mail::fake();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
    }

    /** @description Unfreezes the clock. */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @description Outside APP_ENV=local nothing is written.
     * @input Environment testing; demo:helpdesk.
     * @output Exit 1 with the reason; no project.
     */
    public function test_refuses_outside_a_local_installation(): void
    {
        $this->artisan('demo:helpdesk')->expectsOutputToContain('local installation')->assertExitCode(1);
        $this->assertSame(0, HelpdeskProject::count());
    }

    /**
     * @description A local run writes marked projects and reports (none in the future, only addresses of
     *   example.com, no e-mail, the resolved ones with their day); a second run the same numbers;
     *   --remove leaves only the real data.
     * @input A real project, a real general question and a real log row; --days=7; --days=60 twice; --remove.
     * @output 4 projects (1 key, 1 closed); every state; equal counts; only the real data stay.
     */
    public function test_writes_marked_records_and_removes_only_them(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $real = HelpdeskProject::create(['name' => 'E-shop', 'client' => 'Firma', 'type' => 'web']);
        $question = HelpdeskTicket::create(['number' => HelpdeskTicket::nextNumber(), 'project_id' => null, 'source' => 'email', 'is_verified' => true, 'type' => 'question', 'status' => 'new',
            'description' => 'Skutečný dotaz', 'reporter_name' => 'Jana', 'reporter_email' => 'jana@firma.cz', 'lang' => 'cz']);
        HelpdeskLog::query()->insert(['origin' => '10.0.0.1', 'event_type' => 'project_updated', 'module' => 'HelpdeskProject', 'description' => 'Real row', 'created_at' => now()]);

        foreach ([7, 60] as $days) {
            $this->artisan("demo:helpdesk --days={$days}")->assertExitCode(0);
            $demo = HelpdeskProject::query()->where('name', 'like', '[demo] %')->get();
            $this->assertSame([4, 1, 1], [$demo->count(), $demo->whereNotNull('secret_changed_at')->count(), $demo->where('is_closed', true)->count()]);
            $tickets = HelpdeskTicket::query()->whereKeyNot($question->id)->get();
            $this->assertEqualsCanonicalizing(HelpdeskTicket::STATUSES, $tickets->pluck('status')->unique()->values()->all());
            $this->assertSame([], $tickets->reject(fn ($ticket) => str_ends_with($ticket->reporter_email, '@example.com') && ($ticket->status === 'resolved') === ($ticket->resolved_at !== null)
                && $ticket->created_at <= $ticket->updated_at && $ticket->updated_at <= now())->pluck('number')->all());
            $this->assertSame(0, HelpdeskMessage::where('created_at', '>', now())->count() + HelpdeskLog::where('created_at', '>', now())->count());
        }
        $counts = fn () => [HelpdeskProject::count(), HelpdeskContact::count(), HelpdeskTicket::count(), HelpdeskLog::count()];
        $first = $counts();
        $this->artisan('demo:helpdesk --days=60')->assertExitCode(0);
        $this->assertSame($first, $counts());
        Mail::assertNothingOutgoing();

        $this->artisan('demo:helpdesk --remove')->assertExitCode(0);
        $this->assertSame([$real->id], HelpdeskProject::pluck('id')->all());
        $this->assertSame([$question->id], HelpdeskTicket::pluck('id')->all());
        $this->assertSame([0, 0, ['Real row']], [HelpdeskContact::count(), HelpdeskMessage::count(), HelpdeskLog::pluck('description')->all()]);
    }
}
