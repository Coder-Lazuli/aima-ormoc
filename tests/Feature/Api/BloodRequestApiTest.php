<?php

use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Models\BloodRequest;
use App\Models\BsfVerified;
use Database\Seeders\AuditActionTypeSeeder;
use Tests\Support\BloodUnitFixtures as T;

/*
| R7.4's public tier through the API: a known reference answers with the request's aggregate progress, read through the
| same `PublicRequestRead` as the public request page, so the two cannot disagree about which requests are shown or
| what their counts are. The patient and the slots stay out.
*/

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
    T::seedReferenceData();
});

/** @return array{0: BloodRequest, 1: BsfVerified} */
function bloodRequestApiRequest(BsfKind $kind = BsfKind::BloodBank, bool $published = true): array
{
    static $sequence = 0;
    $sequence++;

    $facility = T::facility("Request Api Facility {$sequence}", $kind);
    $staff = T::staff(T::user(T::profile('Blood', "Staff{$sequence}")), $facility, 'ADMINISTRATOR');
    $request = T::request($facility, $staff, published: $published);

    return [$request, $facility];
}

it('answers a known published request with its progress, the status in words, and whether the facility takes donations (R7.4, R3.1)', function (): void {
    [$request, $facility] = bloodRequestApiRequest();
    $facility->forceFill(['logo_img' => 'bsf/logos/lookup.png'])->saveQuietly();
    T::requestUnit($request, 'WHOLE_BLOOD', 'PENDING');
    T::requestUnit($request, 'WHOLE_BLOOD', 'ON_SITE');

    $this->getJson("/api/v1/blood-requests/{$request->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.reference', (string) $request->getKey())
        ->assertJsonPath('data.status', 'PENDING')
        ->assertJsonPath('data.status_label', 'Pending')
        ->assertJsonPath('data.facility_name', $facility->getFilamentName())
        ->assertJsonPath('data.facility_logo_url', $facility->logoUrl)
        ->assertJsonPath('data.facility_initials', $facility->initials())
        ->assertJsonPath('data.blood_group', 'O+')
        ->assertJsonPath('data.donations_needed', 1)
        ->assertJsonPath('data.units_ready_on_site', 1)
        ->assertJsonPath('data.accepts_donations', true)
        ->assertJsonPath('data.is_emergency', false);
});

it('says a blood station does not take donations, so a donor is not sent to give blood there (R3.1)', function (): void {
    [$request] = bloodRequestApiRequest(BsfKind::BloodStation);

    $this->getJson("/api/v1/blood-requests/{$request->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.accepts_donations', false);
});

it('does not show a request from a suspended facility, the same as the public request page (R3.1)', function (): void {
    [$request, $facility] = bloodRequestApiRequest();
    $facility->forceFill(['status' => BsfStatus::Suspended])->saveQuietly();

    $this->getJson("/api/v1/blood-requests/{$request->getKey()}")->assertNotFound();
});

it('cannot tell a request that is not published from one that does not exist (R7.4)', function (): void {
    [$request] = bloodRequestApiRequest(published: false);

    $unpublished = $this->getJson("/api/v1/blood-requests/{$request->getKey()}")->assertNotFound();
    $unknown = $this->getJson('/api/v1/blood-requests/not-a-real-reference')->assertNotFound();

    expect($unpublished->json('message'))->toBe($unknown->json('message'));
});

it('never carries the patient, the physician, the slots or the handling facility (R7.4, R5.1)', function (): void {
    [$request] = bloodRequestApiRequest();
    $request->update(['physician' => 'PublicApiPhysicianSentinel']);
    T::requestUnit($request, 'WHOLE_BLOOD', 'PENDING');

    $response = $this->getJson("/api/v1/blood-requests/{$request->getKey()}")->assertOk();
    $body = json_encode($response->json());

    expect($body)->not->toContain('Patient')
        ->not->toContain('PublicApiPhysicianSentinel')
        ->not->toContain('Requested')
        ->and($response->json('data'))->not->toHaveKeys(['patient_name', 'physician', 'physician_personnel_id', 'units', 'request_units', 'from_verified_bsf_id']);
});
