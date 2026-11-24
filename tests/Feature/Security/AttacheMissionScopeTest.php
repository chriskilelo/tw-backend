<?php

use App\Models\AlertAttachment;
use App\Models\ReferralAttachment;
use App\Models\ReferralEntry;
use App\Models\ReferralOrganisation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\Feature\Governance\GovernanceWorld;

/**
 * FR-AUTH-014 / BR-001 (UAT K-03, ATT-24): a Ministry Attache works with its
 * own mission's records only. Ministry scoping alone let a Berlin attache
 * list and open London's alerts and inquiries, inquirer contact details
 * included, in the same department. Lists, search and the country profile
 * leave other missions' records out; a direct request for one is refused
 * with 403 (AC2). HQ roles keep the whole department.
 */
beforeEach(function () {
    $this->travelTo(Carbon::parse(GovernanceWorld::TODAY));

    $world = GovernanceWorld::create();
    $this->world = $world;

    $this->londonAttache = $world->member('Ministry Attache', $world->london);
    $this->berlinAttache = $world->member('Ministry Attache', $world->berlin);

    $this->londonAlert = $world->alert($world->london, $world->trade, '2026-10-05 09:00:00', ['country' => 'United Kingdom', 'product_description' => 'Macadamia buyers in Leeds']);
    $this->berlinAlert = $world->alert($world->berlin, $world->trade, '2026-10-06 09:00:00', ['country' => 'Germany', 'product_description' => 'Macadamia buyers in Hamburg']);
    $this->londonInquiry = $world->inquiry($world->london, $world->trade, '2026-10-07 09:00:00', ['description' => 'Tea importer looking for macadamia suppliers', 'inquirer_email' => 'buyer@london.example']);
    $this->berlinInquiry = $world->inquiry($world->berlin, $world->trade, '2026-10-08 09:00:00', ['description' => 'Macadamia processing joint venture']);
});

/**
 * @return array{0: ReferralEntry, 1: ReferralAttachment}
 */
function attacheScopeReferral(string $inquiryId, string $ministryId): array
{
    $referral = ReferralEntry::factory()->create([
        'inquiry_id' => $inquiryId,
        'referral_organisation_id' => ReferralOrganisation::factory()->create(['ministry_id' => $ministryId]),
        'created_by_user_id' => User::factory(),
    ]);

    return [$referral, ReferralAttachment::factory()->create(['referral_entry_id' => $referral->id])];
}

it('lists only the attache\'s own mission\'s alerts and inquiries, whatever filter is sent (TC-FR-AUTH-014-A)', function () {
    $alerts = collect($this->actingAs($this->berlinAttache)->getJson('/api/v1/alerts?per_page=100')->assertOk()->json('data'))->pluck('id');
    $inquiries = collect($this->actingAs($this->berlinAttache)->getJson('/api/v1/inquiries?per_page=100')->assertOk()->json('data'))->pluck('id');

    expect($alerts->all())->toBe([$this->berlinAlert->id])
        ->and($inquiries->all())->toBe([$this->berlinInquiry->id]);

    $london = $this->world->london->id;
    $this->actingAs($this->berlinAttache)->getJson("/api/v1/alerts?mission_id={$london}")->assertOk()->assertJsonPath('meta.total', 0);
    $this->actingAs($this->berlinAttache)->getJson("/api/v1/inquiries?mission_id={$london}")->assertOk()->assertJsonPath('meta.total', 0);
});

it('refuses another mission\'s alert, inquiry, referral and attachment links by direct reference (TC-FR-AUTH-014-B)', function () {
    $alertAttachment = AlertAttachment::factory()->create(['alert_id' => $this->londonAlert->id]);
    [$referral, $referralAttachment] = attacheScopeReferral($this->londonInquiry->id, $this->world->trade->id);

    foreach ([
        "/api/v1/alerts/{$this->londonAlert->id}",
        "/api/v1/inquiries/{$this->londonInquiry->id}",
        "/api/v1/alerts/{$this->londonAlert->id}/attachments/{$alertAttachment->id}",
        "/api/v1/referrals/{$referral->id}/attachments/{$referralAttachment->id}",
    ] as $uri) {
        expect($this->actingAs($this->berlinAttache)->getJson($uri)->status())->toBe(403, $uri);
    }

    $this->actingAs($this->londonAttache)->getJson("/api/v1/alerts/{$this->londonAlert->id}")->assertOk();
    $this->actingAs($this->londonAttache)->getJson("/api/v1/inquiries/{$this->londonInquiry->id}")->assertOk()->assertJsonPath('data.inquirer_email', 'buyer@london.example');
    $this->actingAs($this->londonAttache)->getJson("/api/v1/alerts/{$this->londonAlert->id}/attachments/{$alertAttachment->id}")->assertOk();
    $this->actingAs($this->londonAttache)->getJson("/api/v1/referrals/{$referral->id}/attachments/{$referralAttachment->id}")->assertOk();
});

it('limits an attache\'s knowledge search and country profile to its own mission (TC-FR-AUTH-014-C)', function () {
    $results = collect($this->actingAs($this->berlinAttache)->getJson('/api/v1/search?q=macadamia')->assertOk()->json('data'));

    expect($results->pluck('id')->sort()->values()->all())->toBe(collect([$this->berlinAlert->id, $this->berlinInquiry->id])->sort()->values()->all());

    $this->actingAs($this->berlinAttache)->getJson('/api/v1/search/countries/United%20Kingdom')->assertOk()->assertJsonPath('data.total_alerts', 0);
    $this->actingAs($this->berlinAttache)->getJson('/api/v1/search/countries/Germany')->assertOk()->assertJsonPath('data.total_alerts', 1);
});

it('refuses recording a referral on another mission\'s inquiry (TC-FR-AUTH-014-D)', function () {
    $organisation = ReferralOrganisation::factory()->create(['ministry_id' => $this->world->trade->id, 'active' => true]);
    $body = ['referral_organisation_id' => $organisation->id, 'referral_date' => '2026-10-09'];

    $this->actingAs($this->berlinAttache)->postJson("/api/v1/inquiries/{$this->londonInquiry->id}/referrals", $body)->assertForbidden();
    $this->actingAs($this->londonAttache)->postJson("/api/v1/inquiries/{$this->londonInquiry->id}/referrals", $body)->assertCreated();

    expect(ReferralEntry::query()->where('inquiry_id', $this->londonInquiry->id)->count())->toBe(1);
});

it('gives an attache with no mission posting nothing rather than the whole department (fail closed)', function () {
    $unposted = GovernanceWorld::user('Ministry Attache', $this->world->trade, null);

    $this->actingAs($unposted)->getJson('/api/v1/alerts')->assertOk()->assertJsonPath('meta.total', 0);
    $this->actingAs($unposted)->getJson('/api/v1/inquiries')->assertOk()->assertJsonPath('meta.total', 0);
    $this->actingAs($unposted)->getJson("/api/v1/alerts/{$this->londonAlert->id}")->assertForbidden();
});

it('keeps the whole department for HQ roles (TC-FR-AUTH-014-E)', function (string $roleName) {
    $user = $this->world->member($roleName);

    $alerts = collect($this->actingAs($user)->getJson('/api/v1/alerts?per_page=100')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

    expect($alerts)->toBe(collect([$this->londonAlert->id, $this->berlinAlert->id])->sort()->values()->all());
    $this->actingAs($user)->getJson("/api/v1/inquiries/{$this->londonInquiry->id}")->assertOk();
})->with(['Ministry HQ Officer', 'Ministry PS', 'Ministry HQ Director']);
