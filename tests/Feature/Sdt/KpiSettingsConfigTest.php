<?php

use App\Models\KpiDefinition;
use App\Models\Ministry;
use App\Models\Role;
use App\Models\User;

/**
 * FR-SDT-021 / FR-KPI-001: the KPI definition screen (/sdt/config/kpi-settings). ISS-026: the
 * screen must show which live data an auto KPI counts, and let it be changed.
 */
function kpiSettingsAdministrator(Ministry $ministry): User
{
    $role = Role::query()->firstOrCreate(['name' => 'Ministry Administrator'], ['layer' => '1', 'scope' => 'ministry']);

    return User::factory()->create(['role_id' => $role->id, 'ministry_id' => $ministry->id]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function kpiSettingsDefinition(Ministry $ministry, array $attributes): KpiDefinition
{
    return KpiDefinition::factory()->create(['ministry_id' => $ministry->id, 'active' => true, 'reporting_frequency' => 'quarterly', ...$attributes]);
}

it('TC-FR-SDT-021-A: says whether each KPI is counted live or recorded by hand', function () {
    $ministry = Ministry::factory()->create();
    $administrator = kpiSettingsAdministrator($ministry);
    kpiSettingsDefinition($ministry, ['name' => 'Alerts', 'calculation_method' => 'auto', 'data_source' => 'alerts.count_submitted']);
    kpiSettingsDefinition($ministry, ['name' => 'Forums', 'calculation_method' => 'auto', 'data_source' => 'Periodic Report Engine (Section 2 data)']);
    kpiSettingsDefinition($ministry, ['name' => 'Agreements', 'calculation_method' => 'manual', 'data_source' => null]);

    $rows = collect($this->actingAs($administrator)->getJson('/api/v1/sdt/config/kpi-settings')->assertOk()->json('data'))->keyBy('name');

    expect($rows['Alerts']['source'])->toBe('live')
        ->and($rows['Forums']['source'])->toBe('recorded')
        ->and($rows['Agreements']['source'])->toBe('recorded');
});

it('TC-FR-SDT-021-B: an edit can change the method and data source, and switching to manual clears the source', function () {
    $ministry = Ministry::factory()->create();
    $administrator = kpiSettingsAdministrator($ministry);
    $kpi = kpiSettingsDefinition($ministry, ['name' => 'Disputes', 'calculation_method' => 'manual', 'data_source' => null]);

    $this->actingAs($administrator)
        ->patchJson("/api/v1/sdt/config/kpi-settings/{$kpi->id}", ['calculation_method' => 'auto', 'data_source' => 'inquiries.count_disputes_closed'])
        ->assertOk()
        ->assertJsonPath('data.data_source', 'inquiries.count_disputes_closed')
        ->assertJsonPath('data.source', 'live');

    $this->actingAs($administrator)
        ->patchJson("/api/v1/sdt/config/kpi-settings/{$kpi->id}", ['calculation_method' => 'manual'])
        ->assertOk()
        ->assertJsonPath('data.data_source', null)
        ->assertJsonPath('data.source', 'recorded');
});

it('TC-FR-SDT-021-C: refuses an auto KPI without a data source', function () {
    $ministry = Ministry::factory()->create();
    $administrator = kpiSettingsAdministrator($ministry);
    $kpi = kpiSettingsDefinition($ministry, ['name' => 'Briefs', 'calculation_method' => 'manual', 'data_source' => null]);

    $this->actingAs($administrator)
        ->patchJson("/api/v1/sdt/config/kpi-settings/{$kpi->id}", ['calculation_method' => 'auto'])
        ->assertStatus(422);

    expect($kpi->fresh()->calculation_method)->toBe('manual');
});
