<?php

use App\Enums\UserStatus;
use App\Models\MissionMinistryLink;
use Tests\Feature\Sdt\HqWorkspaceWorld;

/**
 * K-02, FR-SDT-017: GET /sdt/hrmd-dashboard/attaches fills the HRM&D
 * Officer's attache picker. It lists the department's attaches posted at
 * a mission, by mission then name, marking the attache holding each post,
 * with no contact details. The summary endpoint resolves its attache
 * through the same query, so anyone else is 404.
 */
beforeEach(function () {
    $this->world = HqWorkspaceWorld::create();
    $this->hrmd = HqWorkspaceWorld::user('HRM&D Officer', $this->world->trade, null, ['full_name' => 'Hilda HR']);
});

it('lists the department\'s attaches by mission, marking who holds each post (TC-FR-SDT-017-L)', function () {
    $world = $this->world;
    MissionMinistryLink::query()->where('mission_id', $world->berlin->id)->where('ministry_id', $world->trade->id)
        ->update(['active_attache_user_id' => $world->berlinAttache->id]);
    HqWorkspaceWorld::user('Ministry Attache', $world->trade, $world->berlin, ['full_name' => 'Zawadi Junior']);
    HqWorkspaceWorld::user('Ministry Attache', $world->trade, null, ['full_name' => 'Unposted Attache']);
    $gone = HqWorkspaceWorld::user('Ministry Attache', $world->trade, $world->accra, ['full_name' => 'Gone Attache', 'status' => UserStatus::Deactivated]);
    $gone->delete();

    $data = $this->actingAs($this->hrmd)->getJson('/api/v1/sdt/hrmd-dashboard/attaches')->assertOk()->json('data');

    expect(array_map(fn (array $row): string => "{$row['mission']['name']}: {$row['full_name']}", $data))
        ->toBe(['Accra: Brian Attache', 'Berlin: Amina Attache', 'Berlin: Zawadi Junior'])
        ->and(array_column($data, 'posted', 'full_name'))->toBe(['Brian Attache' => false, 'Amina Attache' => true, 'Zawadi Junior' => false])
        ->and(array_keys($data[0]))->toBe(['id', 'full_name', 'mission', 'posted'])
        ->and($data[0]['mission'])->toBe(['id' => $world->accra->id, 'name' => 'Accra', 'host_country' => 'Ghana']);
});

it('opens the attache list to the HRM&D Officer only (TC-FR-SDT-017-M)', function (string $roleName) {
    $this->actingAs($this->world->member($roleName))->getJson('/api/v1/sdt/hrmd-dashboard/attaches')->assertForbidden();
})->with(['Ministry PS', 'Ministry HQ Officer', 'Ministry HQ Director', 'Ministry Attache']);

it('summarises an attache of the department, and answers 404 for anyone else (TC-FR-SDT-017-N)', function () {
    $world = $this->world;
    $unposted = HqWorkspaceWorld::user('Ministry Attache', $world->trade, null);
    $summary = fn (string $userId) => $this->actingAs($this->hrmd)->getJson("/api/v1/sdt/hrmd-dashboard/{$userId}/summary?period_label=Q1+2026");

    $summary($world->berlinAttache->id)->assertOk()->assertJsonPath('data.attache.mission.name', 'Berlin');

    $summary($world->ps->id)->assertNotFound();
    $summary($world->officer->id)->assertNotFound();
    $summary($unposted->id)->assertNotFound();
    $summary($world->miningAttache->id)->assertNotFound();
    $summary('not-a-uuid')->assertNotFound();
});
