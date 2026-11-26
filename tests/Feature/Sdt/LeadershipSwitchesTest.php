<?php

use App\Enums\UserStatus;
use App\Models\Notification;
use App\Models\User;
use App\Services\AlertService;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Sdt\HqWorkspaceWorld;

/**
 * K-08, FR-SDT-003 to 006: GET /sdt/leadership tells the PS dashboard and
 * the Leadership Switches page whether each switch is on, who holds it and
 * since when, and who may be chosen. K-02: who may be chosen is enforced
 * on the server — Acting PS: an active director, Director of External
 * Trade, HQ trade officer or Designated Deputy (SdtService::
 * ACTING_PS_ELIGIBLE_ROLES); Designated Deputy: an active HQ trade officer
 * or Designated Deputy (AlertService::DESIGNATED_DEPUTY_ELIGIBLE_ROLES),
 * the people who can act on the alerts routed to them.
 */
beforeEach(function () {
    Queue::fake();
    HqWorkspaceWorld::role('Acting PS');
    $this->world = HqWorkspaceWorld::create();
});

/**
 * Accounts of the Trade department beyond the fixture's, eligible and not.
 *
 * @return array<string, User>
 */
function leadershipCast(HqWorkspaceWorld $world): array
{
    return [
        'publishing' => HqWorkspaceWorld::user('Ministry Publishing Authority', $world->trade, null, ['full_name' => 'Beatrice Publishing']),
        'deputyRole' => HqWorkspaceWorld::user('Designated Deputy', $world->trade, null, ['full_name' => 'Daniel Deputy']),
        'hrmd' => HqWorkspaceWorld::user('HRM&D Officer', $world->trade, null, ['full_name' => 'Hilda HR']),
        'administrator' => HqWorkspaceWorld::user('Ministry Administrator', $world->trade, null, ['full_name' => 'Mary Admin']),
        'locked' => HqWorkspaceWorld::user('Ministry HQ Officer', $world->trade, null, ['full_name' => 'Locked Officer', 'status' => UserStatus::Locked]),
    ];
}

// --- State (K-08) --------------------------------------------------------------

it('reports both switches off, with the people each may be given to (TC-FR-SDT-004-S)', function () {
    $world = $this->world;
    leadershipCast($world);

    $data = $this->actingAs($world->ps)->getJson('/api/v1/sdt/leadership')->assertOk()->json('data');

    expect($data['ministry'])->toBe(['id' => $world->trade->id, 'name' => 'Trade'])
        ->and($data['acting_ps'])->toMatchArray(['active' => false, 'holder' => null, 'can_manage' => true])
        ->and(array_column($data['acting_ps']['candidates'], 'full_name'))
        ->toBe(['Beatrice Publishing', 'Carol Officer', 'Daniel Deputy', 'David Officer', 'Frank Director'])
        ->and($data['designated_deputy'])->toMatchArray(['active' => false, 'holder' => null, 'can_manage' => true])
        ->and(array_column($data['designated_deputy']['candidates'], 'full_name'))
        ->toBe(['Carol Officer', 'Daniel Deputy', 'David Officer'])
        ->and(array_keys($data['acting_ps']['candidates'][0]))->toBe(['id', 'full_name', 'role']);
});

it('names the holder of each switch that is on, by standing role, and since when (TC-FR-SDT-004-T)', function () {
    $world = $this->world;
    $this->travelTo(now()->setDate(2026, 11, 3)->setTime(9, 0));
    $this->actingAs($world->ps)->postJson('/api/v1/sdt/acting-ps/activate', ['user_id' => $world->director->id])->assertOk();
    $this->actingAs($world->ps)->postJson('/api/v1/sdt/designated-deputy/activate', ['user_id' => $world->otherOfficer->id])->assertOk();
    $this->travelBack();

    $data = $this->actingAs($world->ps)->getJson('/api/v1/sdt/leadership')->assertOk()->json('data');

    expect($data['acting_ps']['active'])->toBeTrue()
        ->and($data['acting_ps']['holder'])->toMatchArray([
            'id' => $world->director->id,
            'full_name' => 'Frank Director',
            'role' => ['name' => 'Ministry HQ Director'],
            'status' => 'active',
        ])
        ->and($data['acting_ps']['holder']['since'])->toStartWith('2026-11-03')
        ->and($data['designated_deputy']['holder'])->toMatchArray([
            'id' => $world->otherOfficer->id,
            'role' => ['name' => 'Ministry HQ Officer'],
        ]);
});

it('shows an Acting PS the Acting PS switch without letting it choose anyone (TC-FR-SDT-004-U)', function () {
    $world = $this->world;
    $this->actingAs($world->ps)->postJson('/api/v1/sdt/acting-ps/activate', ['user_id' => $world->director->id])->assertOk();

    $data = $this->actingAs($world->director->fresh())->getJson('/api/v1/sdt/leadership')->assertOk()->json('data');

    expect($data['acting_ps'])->toMatchArray(['active' => true, 'can_manage' => false, 'candidates' => []])
        ->and($data['designated_deputy']['can_manage'])->toBeTrue()
        ->and($data['designated_deputy']['candidates'])->not->toBeEmpty();
});

it('still names a holder whose account has since been deactivated, so the screen can warn (TC-FR-SDT-003-W)', function () {
    $world = $this->world;
    $this->actingAs($world->ps)->postJson('/api/v1/sdt/designated-deputy/activate', ['user_id' => $world->otherOfficer->id])->assertOk();
    $world->otherOfficer->forceFill(['status' => UserStatus::Deactivated])->save();
    $world->otherOfficer->delete();

    $this->actingAs($world->ps)->getJson('/api/v1/sdt/leadership')
        ->assertOk()
        ->assertJsonPath('data.designated_deputy.holder.full_name', 'David Officer')
        ->assertJsonPath('data.designated_deputy.holder.status', 'deactivated');
});

it('lets the Ministry Administrator read its own department only (TC-FR-SDT-004-V)', function () {
    $world = $this->world;
    $administrator = $world->member('Ministry Administrator');

    $this->actingAs($administrator)->getJson('/api/v1/sdt/leadership')->assertOk()->assertJsonPath('data.ministry.id', $world->trade->id);
    $this->actingAs($administrator)->getJson("/api/v1/sdt/leadership?ministry_id={$world->mining->id}")->assertNotFound();
});

it('makes a System Administrator name the department (TC-FR-SDT-004-X)', function () {
    $world = $this->world;
    $systemAdministrator = $world->member('System Administrator');

    $this->actingAs($systemAdministrator)->getJson('/api/v1/sdt/leadership')->assertStatus(422);
    $this->actingAs($systemAdministrator)->getJson('/api/v1/sdt/leadership?ministry_id=not-a-uuid')->assertStatus(422);
    $this->actingAs($systemAdministrator)->getJson('/api/v1/sdt/leadership?ministry_id='.fake()->uuid())->assertNotFound();
    $this->actingAs($systemAdministrator)->getJson("/api/v1/sdt/leadership?ministry_id={$world->mining->id}")
        ->assertOk()
        ->assertJsonPath('data.ministry.name', 'Mining');
});

it('refuses every role that operates neither switch (TC-FR-SDT-004-Y)', function (string $roleName) {
    $this->actingAs($this->world->member($roleName))->getJson('/api/v1/sdt/leadership')->assertForbidden();
})->with(['Ministry HQ Officer', 'Ministry HQ Director', 'Ministry Attache', 'HRM&D Officer', 'Head of Mission', 'MFA HQ Officer']);

// --- Acting PS eligibility (FR-SDT-004) -----------------------------------------

it('accepts a director, the Director of External Trade, an HQ officer or a Designated Deputy as Acting PS (TC-FR-SDT-004-E)', function (string $roleName) {
    $world = $this->world;
    $candidate = HqWorkspaceWorld::user($roleName, $world->trade);

    $this->actingAs($world->ps)->postJson('/api/v1/sdt/acting-ps/activate', ['user_id' => $candidate->id])->assertOk();
    expect($candidate->fresh()->role->name)->toBe('Acting PS');
})->with(['Ministry HQ Director', 'Ministry Publishing Authority', 'Ministry HQ Officer', 'Designated Deputy']);

it('refuses an attache, the HRM&D Officer, an administrator or an inactive account as Acting PS (TC-FR-SDT-004-F)', function (string $castMember) {
    $world = $this->world;
    $cast = leadershipCast($world) + ['attache' => $world->berlinAttache];
    $candidate = $cast[$castMember];

    $this->actingAs($world->ps)->postJson('/api/v1/sdt/acting-ps/activate', ['user_id' => $candidate->id])
        ->assertStatus(422)
        ->assertJsonPath('errors.0', 'The Acting PS must be an active director, Director of External Trade, HQ trade officer or Designated Deputy of the department.');

    expect($world->trade->fresh()->acting_ps_active)->toBeFalse()
        ->and($candidate->fresh()->role->name)->not->toBe('Acting PS');
})->with(['attache', 'hrmd', 'administrator', 'locked']);

// --- Designated Deputy eligibility (FR-SDT-003) ---------------------------------

it('accepts an HQ officer or a Designated Deputy account as deputy (TC-FR-SDT-003-E)', function (string $roleName) {
    $world = $this->world;
    $candidate = HqWorkspaceWorld::user($roleName, $world->trade);

    $this->actingAs($world->ps)->postJson('/api/v1/sdt/designated-deputy/activate', ['user_id' => $candidate->id])->assertOk();
    expect($world->trade->fresh()->designated_deputy_user_id)->toBe($candidate->id);
})->with(['Ministry HQ Officer', 'Designated Deputy']);

it('refuses a director, an attache, the HRM&D Officer, an administrator or an inactive account as deputy (TC-FR-SDT-003-F)', function (string $castMember) {
    $world = $this->world;
    $cast = leadershipCast($world) + ['director' => $world->director, 'attache' => $world->berlinAttache];

    $this->actingAs($world->ps)->postJson('/api/v1/sdt/designated-deputy/activate', ['user_id' => $cast[$castMember]->id])
        ->assertStatus(422)
        ->assertJsonPath('errors.0', 'The designated deputy must be an active HQ trade officer or Designated Deputy of the department.');

    expect($world->trade->fresh()->designated_deputy_active)->toBeFalse();
})->with(['director', 'attache', 'hrmd', 'administrator', 'locked']);

// --- Routing fallback (FR-ALERT-005, FR-ALERT-008) -------------------------------

it('routes a new alert to the PS when the active deputy\'s account has been deactivated (TC-FR-ALERT-008-F)', function () {
    $world = $this->world;
    $this->actingAs($world->ps)->postJson('/api/v1/sdt/designated-deputy/activate', ['user_id' => $world->otherOfficer->id])->assertOk();
    $world->otherOfficer->forceFill(['status' => UserStatus::Deactivated])->save();
    $world->otherOfficer->delete();

    app(AlertService::class)->submitAlert(['country' => 'Germany', 'intelligence_type' => 'opportunities'], $world->berlinAttache);

    expect(Notification::query()->where('recipient_user_id', $world->ps->id)->where('trigger_type', 'alert_routed')->count())->toBe(1)
        ->and(Notification::query()->where('recipient_user_id', $world->otherOfficer->id)->where('trigger_type', 'alert_routed')->exists())->toBeFalse();
});

it('still routes a new alert to an active deputy (TC-FR-ALERT-008-G)', function () {
    $world = $this->world;
    $this->actingAs($world->ps)->postJson('/api/v1/sdt/designated-deputy/activate', ['user_id' => $world->otherOfficer->id])->assertOk();

    app(AlertService::class)->submitAlert(['country' => 'Germany', 'intelligence_type' => 'opportunities'], $world->berlinAttache);

    expect(Notification::query()->where('recipient_user_id', $world->otherOfficer->id)->where('trigger_type', 'alert_routed')->count())->toBe(1)
        ->and(Notification::query()->where('recipient_user_id', $world->ps->id)->where('trigger_type', 'alert_routed')->exists())->toBeFalse();
});
