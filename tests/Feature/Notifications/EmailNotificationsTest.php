<?php

use App\Enums\UserStatus;
use App\Jobs\SendNotificationEmail;
use App\Models\Ministry;
use App\Models\Mission;
use App\Models\MissionMinistryLink;
use App\Models\PeriodicReport;
use App\Models\Role;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\ReportService;
use Illuminate\Support\Facades\Queue;

/**
 * FR-NOTIF-002/006: which events also send an email, to whom, and which a
 * user may opt out of.
 */
function emailRole(string $name, string $scope = 'ministry'): Role
{
    return Role::query()->firstOrCreate(['name' => $name], ['layer' => '2', 'scope' => $scope]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function emailUser(string $role, ?Ministry $ministry = null, array $attributes = []): User
{
    return User::factory()->create([
        'role_id' => emailRole($role)->id,
        'ministry_id' => $ministry?->id,
        'status' => UserStatus::Active,
        ...$attributes,
    ]);
}

function emailedTo(string $triggerSubject): array
{
    $emails = [];
    Queue::assertPushed(SendNotificationEmail::class, function (SendNotificationEmail $job) use ($triggerSubject, &$emails): bool {
        if ($job->subject === $triggerSubject) {
            $emails[] = $job->email;
        }

        return true;
    });

    return $emails;
}

it('TC-FR-NOTIF-007-A: emails each newly emailed event with its own subject', function (string $trigger, string $subject) {
    Queue::fake();
    $recipient = emailUser('Ministry HQ Officer');

    app(NotificationService::class)->notify($recipient, $trigger, 'Something happened.', '/somewhere');

    Queue::assertPushed(SendNotificationEmail::class, fn (SendNotificationEmail $job): bool => $job->email === $recipient->email
        && $job->subject === $subject
        && $job->message === 'Something happened.'
        && $job->link === '/somewhere');
})->with([
    ['report_submitted', 'Your report was submitted — TradeWatch'],
    ['report_received', 'A quarterly report was submitted — TradeWatch'],
    ['directive_status_changed', 'A directive was updated — TradeWatch'],
    ['directive_revised', 'A directive was revised — TradeWatch'],
    ['directive_follow_up', 'HQ followed up on a directive — TradeWatch'],
    ['alert_feedback_posted', 'New feedback on an alert — TradeWatch'],
    ['inquiry_hq_notified', 'An inquiry was flagged for HQ — TradeWatch'],
    ['approval_requested', 'A PS change is waiting for your approval — TradeWatch'],
    ['approval_decided', 'Your PS change request was decided — TradeWatch'],
    ['account_locked', 'Your TradeWatch account is locked'],
    ['account_unlocked', 'Your TradeWatch account is unlocked'],
    ['acting_ps_activated', 'You are now Acting PS — TradeWatch'],
    ['acting_ps_deactivated', 'Your Acting PS assignment has ended — TradeWatch'],
    ['designated_deputy_activated', 'You are now the Designated Deputy — TradeWatch'],
    ['designated_deputy_deactivated', 'Your Designated Deputy role has ended — TradeWatch'],
]);

it('TC-FR-NOTIF-007-B: respects an opt-out for routine events, but never for account or role changes', function () {
    Queue::fake();
    $recipient = emailUser('Ministry Attache', null, [
        'email_notification_preferences' => ['directive_revised' => false, 'account_locked' => false, 'acting_ps_activated' => false],
    ]);
    $service = app(NotificationService::class);

    $service->notify($recipient, 'directive_revised', 'Revised.');
    $service->notify($recipient, 'account_locked', 'Locked.');
    $service->notify($recipient, 'acting_ps_activated', 'Acting.');

    expect(collect(emailedTo('A directive was revised — TradeWatch')))->toBeEmpty()
        ->and(emailedTo('Your TradeWatch account is locked'))->toBe([$recipient->email])
        ->and(emailedTo('You are now Acting PS — TradeWatch'))->toBe([$recipient->email]);
});

it('TC-FR-NOTIF-007-C: keeps routine updates in the app only', function (string $trigger) {
    Queue::fake();

    app(NotificationService::class)->notify(emailUser('Ministry Attache'), $trigger, 'Routine.');

    Queue::assertNotPushed(SendNotificationEmail::class);
})->with(['alert_acknowledged', 'alert_edited', 'directive_note_added']);

it('TC-FR-RPT-014-C: a submitted report emails the attache a receipt and tells department leadership and the officers covering the mission', function () {
    Queue::fake();
    $ministry = Ministry::factory()->create();
    $mission = Mission::factory()->create(['name' => 'Berlin', 'host_country' => 'Germany']);
    MissionMinistryLink::factory()->create(['ministry_id' => $ministry->id, 'mission_id' => $mission->id]);
    $attache = emailUser('Ministry Attache', $ministry, ['mission_id' => $mission->id]);
    $ps = emailUser('Ministry PS', $ministry);
    $director = emailUser('Ministry HQ Director', $ministry);
    $covering = emailUser('Ministry HQ Officer', $ministry, ['portfolio' => ['mission_ids' => [$mission->id], 'countries' => [], 'sectors' => []]]);
    $notCovering = emailUser('Ministry HQ Officer', $ministry);
    $deactivatedDirector = emailUser('Ministry HQ Director', $ministry, ['status' => UserStatus::Deactivated]);
    $otherDepartmentPs = emailUser('Ministry PS', Ministry::factory()->create());
    $report = PeriodicReport::factory()->create([
        'ministry_id' => $ministry->id,
        'mission_id' => $mission->id,
        'authored_by_user_id' => $attache->id,
        'reporting_period_label' => 'Q1 2026',
        'period_start_date' => '2026-07-01',
        'period_end_date' => '2026-09-30',
        'status' => 'draft',
    ]);

    app(ReportService::class)->submitReport($report, $attache);

    expect(emailedTo('Your report was submitted — TradeWatch'))->toBe([$attache->email])
        ->and(emailedTo('A quarterly report was submitted — TradeWatch'))->toEqualCanonicalizing([$ps->email, $director->email, $covering->email])
        ->and(emailedTo('A quarterly report was submitted — TradeWatch'))->not->toContain($notCovering->email, $deactivatedDirector->email, $otherDepartmentPs->email);
});

it('TC-FR-AUTH-009-G: the sign-in that locks an account emails its owner', function () {
    Queue::fake();
    $user = emailUser('Ministry HQ Officer', Ministry::factory()->create(), ['password' => 'Correct-Horse-1']);

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'wrong-password']);
    }

    expect(emailedTo('Your TradeWatch account is locked'))->toBe([$user->email]);
});

it('TC-FR-AUTH-009-H: unlocking an account emails its owner', function () {
    Queue::fake();
    $administrator = emailUser('System Administrator', null);
    $locked = emailUser('Ministry HQ Officer', Ministry::factory()->create(), ['status' => UserStatus::Locked, 'failed_login_attempts' => 5]);

    $this->actingAs($administrator)->postJson("/api/v1/users/{$locked->id}/unlock")->assertOk();

    expect(emailedTo('Your TradeWatch account is unlocked'))->toBe([$locked->email]);
});

it('TC-FR-SDT-004-D: switching an Acting PS on and off tells the person', function () {
    Queue::fake();
    $ministry = Ministry::factory()->create();
    $ps = emailUser('Ministry PS', $ministry);
    emailRole('Acting PS');
    $officer = emailUser('Ministry HQ Officer', $ministry);

    $this->actingAs($ps)->postJson('/api/v1/sdt/acting-ps/activate', ['user_id' => $officer->id])->assertOk();
    $this->actingAs($ps)->postJson('/api/v1/sdt/acting-ps/deactivate')->assertOk();

    expect(emailedTo('You are now Acting PS — TradeWatch'))->toBe([$officer->email])
        ->and(emailedTo('Your Acting PS assignment has ended — TradeWatch'))->toBe([$officer->email]);
});

it('TC-FR-SDT-003-B: switching a Designated Deputy on and off tells the person', function () {
    Queue::fake();
    $ministry = Ministry::factory()->create();
    $ps = emailUser('Ministry PS', $ministry);
    $officer = emailUser('Ministry HQ Officer', $ministry);

    $this->actingAs($ps)->postJson('/api/v1/sdt/designated-deputy/activate', ['user_id' => $officer->id])->assertOk();
    $this->actingAs($ps)->postJson('/api/v1/sdt/designated-deputy/deactivate')->assertOk();

    expect(emailedTo('You are now the Designated Deputy — TradeWatch'))->toBe([$officer->email])
        ->and(emailedTo('Your Designated Deputy role has ended — TradeWatch'))->toBe([$officer->email]);
});
