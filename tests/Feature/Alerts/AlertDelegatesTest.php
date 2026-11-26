<?php

use App\Enums\UserStatus;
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
