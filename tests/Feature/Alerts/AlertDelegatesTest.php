<?php

use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Sdt\HqWorkspaceWorld;

/**
 * K-02, FR-ALERT-007, FR-SDT-002: GET /alerts/{id}/delegates fills the PS's
 * delegation picker. It lists exactly the people the delegation request
 * accepts (AlertService::eligibleDelegates()), flags HQ officers whose
 * portfolio covers the alert (FR-SDT-012), and returns no contact details.
 */
beforeEach(function () {
    Queue::fake();
    $this->world = HqWorkspaceWorld::create();
});

it('lists the active directors and HQ officers of the alert\'s department, and nobody else (TC-FR-ALERT-007-L)', function () {
    $world = $this->world;
    $publishing = HqWorkspaceWorld::user('Ministry Publishing Authority', $world->trade, null, ['full_name' => 'Beatrice Publishing']);
    HqWorkspaceWorld::user('Ministry HQ Officer', $world->trade, null, ['full_name' => 'Locked Officer', 'status' => UserStatus::Locked]);
    HqWorkspaceWorld::user('Ministry HQ Officer', $world->trade, null, ['full_name' => 'Pending Officer', 'status' => UserStatus::ActivationPending]);
    HqWorkspaceWorld::user('HRM&D Officer', $world->trade, null, ['full_name' => 'Hilda HR']);
    HqWorkspaceWorld::user('Ministry Administrator', $world->trade, null, ['full_name' => 'Mary Admin']);
    $gone = HqWorkspaceWorld::user('Ministry HQ Officer', $world->trade, null, ['full_name' => 'Gone Officer', 'status' => UserStatus::Deactivated]);
    $gone->delete();

    $data = $this->actingAs($world->ps)->getJson("/api/v1/alerts/{$world->alert()->id}/delegates")->assertOk()->json('data');

    expect(array_column($data, 'full_name'))->toBe(['Beatrice Publishing', 'Carol Officer', 'David Officer', 'Frank Director'])
        ->and(array_column($data, 'id'))->toContain($publishing->id)
        ->and(array_keys($data[0]))->toBe(['id', 'full_name', 'role', 'in_portfolio', 'is_assignee'])
        ->and($data[3]['role'])->toBe(['name' => 'Ministry HQ Director']);
});

it('flags the HQ officers whose portfolio covers the alert, by mission or by sector (TC-FR-ALERT-007-M)', function () {
    $world = $this->world;
    $byName = fn (array $rows): array => array_column($rows, 'in_portfolio', 'full_name');

    $berlin = $this->actingAs($world->ps)->getJson("/api/v1/alerts/{$world->alert()->id}/delegates")->json('data');
    $accraTea = $this->actingAs($world->ps)->getJson('/api/v1/alerts/'.$world->alert(['mission_id' => $world->accra->id, 'country' => 'Ghana', 'sector' => 'Tea exports'])->id.'/delegates')->json('data');
    $london = $this->actingAs($world->ps)->getJson('/api/v1/alerts/'.$world->alert(['mission_id' => $world->london->id, 'country' => 'United Kingdom'])->id.'/delegates')->json('data');

    expect($byName($berlin))->toBe(['Carol Officer' => true, 'David Officer' => false, 'Frank Director' => false])
        ->and($byName($accraTea)['Carol Officer'])->toBeTrue()
        ->and($byName($london)['Carol Officer'])->toBeFalse();
});

it('marks the current assignee of a delegated alert (TC-FR-ALERT-007-N)', function () {
    $world = $this->world;
    $alert = $world->assignedAlert($world->otherOfficer);

    $data = $this->actingAs($world->ps)->getJson("/api/v1/alerts/{$alert->id}/delegates")->json('data');

    expect(array_column($data, 'is_assignee', 'full_name'))->toBe(['Carol Officer' => false, 'David Officer' => true, 'Frank Director' => false]);
});

it('opens the list to the PS and Acting PS only (TC-FR-ALERT-007-O)', function () {
    $world = $this->world;
    $alert = $world->alert();
    $url = "/api/v1/alerts/{$alert->id}/delegates";

    $this->actingAs(HqWorkspaceWorld::user('Acting PS', $world->trade))->getJson($url)->assertOk();

    foreach ([$world->officer, $world->director, $world->berlinAttache, $world->member('Head of Mission'), $world->member('Ministry Administrator')] as $refused) {
        $this->actingAs($refused)->getJson($url)->assertForbidden();
    }
});

// Its own test: requests within one test share the container, so a request
// bound to Trade first would leak its ministry binding into this one.
it('never shows another department\'s PS the alert at all (TC-NFR-SEC-006-DLG)', function () {
    $world = $this->world;

    $this->actingAs(HqWorkspaceWorld::user('Ministry PS', $world->mining))
        ->getJson("/api/v1/alerts/{$world->alert()->id}/delegates")
        ->assertNotFound();
});

it('accepts every person the list offers and refuses anyone it leaves out (TC-FR-ALERT-007-P)', function () {
    $world = $this->world;
    $alert = $world->alert();
    $locked = HqWorkspaceWorld::user('Ministry HQ Officer', $world->trade, null, ['status' => UserStatus::Locked]);

    $offered = array_column($this->actingAs($world->ps)->getJson("/api/v1/alerts/{$alert->id}/delegates")->json('data'), 'id');

    $this->actingAs($world->ps)->postJson("/api/v1/alerts/{$alert->id}/delegate", ['delegate_user_ids' => [$locked->id]])
        ->assertStatus(422);
    $this->actingAs($world->ps)->postJson("/api/v1/alerts/{$alert->id}/delegate", ['delegate_user_ids' => $offered])
        ->assertOk()
        ->assertJsonPath('data.assigned_to.id', $offered[0]);
});

// --- The delegation note (FR-ALERT-007 AC1) ---------------------------------------

it('logs the delegation with the delegating user, delegates and note, and sends each delegate the note (TC-FR-ALERT-007-T)', function () {
    $world = $this->world;
    $alert = $world->alert();

    $this->actingAs($world->ps)->postJson("/api/v1/alerts/{$alert->id}/delegate", [
        'delegate_user_ids' => [$world->officer->id, $world->director->id],
        'note' => '  Please check the buyer before we reply.  ',
    ])->assertOk();

    $entry = AuditLog::query()->where('action', 'alert.delegated')->where('affected_entity_id', $alert->id)->sole();
    expect($entry->user_id)->toBe($world->ps->id)
        ->and($entry->ministry_id)->toBe($world->trade->id)
        // jsonb reorders object keys, so compare without key order.
        ->and($entry->changes)->toEqual([
            'delegate_user_ids' => [$world->officer->id, $world->director->id],
            'note' => 'Please check the buyer before we reply.',
        ]);

    foreach ([$world->officer, $world->director] as $delegate) {
        expect(Notification::query()->where('recipient_user_id', $delegate->id)->where('trigger_type', 'alert_routed')->sole()->message)
            ->toBe("Alert {$alert->reference_number} has been delegated to you by Esther PS. Note: “Please check the buyer before we reply.”");
    }
});

it('stores no note and adds none to the message when the note is left blank (TC-FR-ALERT-007-V)', function () {
    $world = $this->world;
    $alert = $world->alert();

    $this->actingAs($world->ps)->postJson("/api/v1/alerts/{$alert->id}/delegate", [
        'delegate_user_ids' => [$world->officer->id],
        'note' => '   ',
    ])->assertOk();

    expect(AuditLog::query()->where('action', 'alert.delegated')->sole()->changes['note'])->toBeNull()
        ->and(Notification::query()->where('recipient_user_id', $world->officer->id)->sole()->message)->not->toContain('Note:');
});

it('shows the latest delegation note to the PS and its delegates only (TC-FR-ALERT-007-U)', function () {
    $world = $this->world;
    $alert = $world->alert();
    $this->actingAs($world->ps)->postJson("/api/v1/alerts/{$alert->id}/delegate", ['delegate_user_ids' => [$world->otherOfficer->id], 'note' => 'First thoughts.'])->assertOk();
    $this->actingAs($world->ps)->postJson("/api/v1/alerts/{$alert->id}/delegate", ['delegate_user_ids' => [$world->officer->id, $world->director->id], 'note' => 'Over to you two.'])->assertOk();
    $delegation = fn ($viewer) => $this->actingAs($viewer)->getJson("/api/v1/alerts/{$alert->id}")->assertOk()->json('data.delegation');

    $seenByPs = $delegation($world->ps);
    expect($seenByPs['note'])->toBe('Over to you two.')
        ->and($seenByPs['delegated_by'])->toBe(['id' => $world->ps->id, 'full_name' => 'Esther PS'])
        ->and(array_column($seenByPs['delegates'], 'full_name'))->toBe(['Carol Officer', 'Frank Director'])
        ->and($seenByPs['delegated_at'])->not->toBeNull();

    expect($delegation($world->officer)['note'])->toBe('Over to you two.')
        ->and($delegation($world->director)['note'])->toBe('Over to you two.')
        ->and($delegation($world->otherOfficer))->toBeNull()
        ->and($delegation($world->berlinAttache))->toBeNull()
        ->and($delegation($world->member('Head of Mission')))->toBeNull();
});

it('returns no delegation for an alert never delegated (TC-FR-ALERT-007-W)', function () {
    $this->actingAs($this->world->ps)->getJson("/api/v1/alerts/{$this->world->alert()->id}")
        ->assertOk()
        ->assertJsonPath('data.delegation', null);
});
