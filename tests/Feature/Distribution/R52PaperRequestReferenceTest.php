<?php

use App\Actions\ChangeDonationTargetAction;
use App\Actions\EarmarkUnverifiedFacilityRequestAction;
use App\Actions\ReleaseLinkedUnitAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\BloodUnitStatus;
use App\Enums\DonationAction;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Filament\Facility\Resources\BloodUnits\RelationManagers\TimelineRelationManager as UnitTimeline;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ViewDonationAttempt;
use App\Filament\Facility\Resources\DonationAttempts\RelationManagers\TimelineRelationManager as AttemptTimeline;
use App\Services\BloodRequests\PaperRequestReference;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.2 - an unverified facility's paper request is on no request list: it is reached from the donation or the unit it
| was made for. So their histories name it, and it names where it came from, which keeps it findable after the
| donation has been redirected or the unit released.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');
    $this->unverified = T::unverifiedFacility('Outreach Station');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

function paperRequestInput(object $unverified): array
{
    return [
        'from_unverified_bsf_id' => $unverified->getKey(),
        'physician' => 'Dr. Lorna Reyes',
        'patient_name' => 'Maria Santos',
        'blood_type' => 'O',
        'rh_factor' => 'POSITIVE',
        'slots' => [['component' => 'WHOLE_BLOOD', 'quantity' => 1]],
    ];
}

it('names the paper request in the donation\'s history, and finds the donation again after it was redirected elsewhere (R5.2)', function (): void {
    $attempt = app(StartDonationAttemptAction::class)->handle(
        T::donor(T::profile('Creator', 'Donor')),
        $this->bank,
        $this->staff,
        unverifiedRequest: paperRequestInput($this->unverified),
    );
    $request = $attempt->request;

    app(ChangeDonationTargetAction::class)->handle(
        $attempt->fresh(),
        DonationAction::ChangeToWalkIn,
        ['details' => 'The family went elsewhere.'],
        $this->staff,
    );

    // The attempt no longer points at the request, but the request still points back at it.
    expect($attempt->fresh()->request_id)->toBeNull()
        ->and(app(PaperRequestReference::class)->attemptId($request))->toBe($attempt->getKey());

    Livewire::test(AttemptTimeline::class, ['ownerRecord' => $attempt->fresh(), 'pageClass' => ViewDonationAttempt::class])
        ->assertSuccessful()
        ->assertSee('Paper request')
        ->assertSee('Outreach Station')
        ->assertSee('SANTOS')
        // B62: the way back to a request no list shows.
        ->assertSeeHtml('href="'.BloodRequestResource::getUrl('view', ['record' => $request->getKey()]).'"');

    // And the request, which no list shows, says which donation it was made for.
    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertSuccessful()
        ->assertSee('Donation attempt #'.$attempt->getKey());
});

it('names the paper request in the unit\'s history, and finds the unit again after it was released (R5.2)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    $request = app(EarmarkUnverifiedFacilityRequestAction::class)->handle(paperRequestInput($this->unverified), $unit->getKey(), $this->bank, $this->staff);

    app(ReleaseLinkedUnitAction::class)->handle($unit->refresh(), 'Needed for another patient.', $this->staff);

    expect($unit->fresh()->request_id)->toBeNull()
        ->and(app(PaperRequestReference::class)->unitSerial($request))->toBe($unit->getKey());

    Livewire::test(UnitTimeline::class, ['ownerRecord' => $unit->fresh(), 'pageClass' => ViewBloodUnit::class])
        ->assertSuccessful()
        ->assertSee('Paper request')
        ->assertSee('Outreach Station')
        ->assertSeeHtml('href="'.BloodRequestResource::getUrl('view', ['record' => $request->getKey()]).'"');
});

it('gives the patient only to the facility that administers the paper request, and names no other request (R5.2, R7.4)', function (): void {
    $request = T::request($this->bank, $this->staff, forUnverifiedFacility: $this->unverified);
    $ordinary = T::request($this->bank, $this->staff);
    $other = T::facility('Other Blood Bank');
    $reference = app(PaperRequestReference::class);

    expect($reference->line($request, $this->bank->getKey()))->toContain('Outreach Station')->toContain('Patient')
        ->and($reference->line($request, $other->getKey()))->toContain('Outreach Station')->not->toContain('Patient')
        ->and($reference->line($ordinary, $this->bank->getKey()))->toBeNull();
});
