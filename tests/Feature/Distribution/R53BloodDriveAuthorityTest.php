<?php

use App\Actions\CreateBloodDriveAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\BsfKind;
use App\Models\BloodDrive;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.3-EX1 and R5.3-EX2 - who may host a drive, and who may change one.
|
| EX1 is asymmetric on purpose: any verified BSF may host, but a station still
| cannot record a donation under it. Those are two different gates, so both
| halves are asserted - the station can create, and the station is then refused
| at intake.
|
| EX2 is the security-relevant one, so it is proven three ways that can each fail
| alone: a plain staff account, an administrator of a different facility, and
| the policy grant the facility panel will consult.
*/

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 9, 29, 12, 0, 0));

    T::seedReferenceData();

    $this->bank = T::facility('Host Bank');
    $this->admin = T::staff(T::user(T::profile('Host', 'Admin')), $this->bank, 'ADMINISTRATOR');
    $this->clerk = T::staff(T::user(T::profile()), $this->bank, 'STAFF');
    $this->other = T::facility('Other Bank');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** The data CreateBloodDriveAction needs, with a window that is currently upcoming. */
function driveDetails(array $overrides = []): array
{
    return [
        'start' => Carbon::create(2026, 10, 5, 8, 0, 0),
        'end' => Carbon::create(2026, 10, 5, 18, 0, 0),
        'venue_name' => 'Ormoc City Hall',
        'venue_latitude' => 11.0059,
        'venue_longitude' => 124.6075,
        'complete_address' => 'Rizal St, Ormoc City, Leyte',
        ...$overrides,
    ];
}

it('lets an administrator of a blood bank host a drive', function (): void {
    $drive = app(CreateBloodDriveAction::class)->handle($this->bank, driveDetails(), $this->admin);

    expect($drive->headed_by_verified_bsf)->toBe($this->bank->getKey())
        ->and($drive->created_by)->toBe($this->admin->getKey())
        ->and($drive->isUpcoming())->toBeTrue();
});

it('lets a blood station host a drive, since hosting is organisational only', function (): void {
    // R5.3-EX1: BLOOD_BANK and BLOOD_STATION are named as equally able to host.
    $station = T::facility('Host Station', BsfKind::BloodStation);
    $stationAdmin = T::staff(T::user(T::profile('Station', 'Admin')), $station, 'ADMINISTRATOR');

    $drive = app(CreateBloodDriveAction::class)->handle($station, driveDetails(), $stationAdmin);

    expect($drive->headed_by_verified_bsf)->toBe($station->getKey());
});

it('refuses to record a donation at a station-hosted drive by the station itself', function (): void {
    // The other half of EX1. Hosting is free; collecting is not - a station's
    // collection happens through a participating partner blood bank, and the
    // guard is what proves which facility that is.
    $station = T::facility('Host Station', BsfKind::BloodStation);
    $stationAdmin = T::staff(T::user(T::profile('Station', 'Admin')), $station, 'ADMINISTRATOR');
    $donor = T::donor(T::profile('Donor', 'One'));

    expect(fn () => app(StartDonationAttemptAction::class)
        ->handle($donor, $station, $stationAdmin))
        ->toThrow(AuthorizationException::class);
});

it('refuses a drive created by a plain staff account', function (): void {
    // R5.3-EX2 lists creation among the mutating actions, so it is
    // ADMINISTRATOR-only like the other six.
    expect(fn () => app(CreateBloodDriveAction::class)->handle($this->bank, driveDetails(), $this->clerk))
        ->toThrow(AuthorizationException::class);

    expect(BloodDrive::query()->count())->toBe(0);
});

it('refuses a drive created by an administrator of another facility', function (): void {
    $stranger = T::staff(T::user(T::profile('Stranger', 'Admin')), $this->other, 'ADMINISTRATOR');

    expect(fn () => app(CreateBloodDriveAction::class)->handle($this->bank, driveDetails(), $stranger))
        ->toThrow(AuthorizationException::class);
});

it('refuses a drive whose window ends before it starts', function (): void {
    // R5.3 does not state this, but every derived reading depends on it: an
    // inverted window reads as finished while its start is still ahead.
    expect(fn () => app(CreateBloodDriveAction::class)->handle($this->bank, driveDetails([
        'start' => Carbon::create(2026, 10, 5, 18, 0, 0),
        'end' => Carbon::create(2026, 10, 5, 8, 0, 0),
    ]), $this->admin))->toThrow(ValidationException::class);
});

it('grants the host administrator a policy update and nobody else', function (): void {
    // The grant the facility panel will consult once a BloodDriveResource
    // exists. Proved here because it is a distinct fact from the action's
    // refusal: the action is the enforcement point, the policy is the UI gate.
    $drive = app(CreateBloodDriveAction::class)->handle($this->bank, driveDetails(), $this->admin);

    $foreignAdmin = T::staff(T::user(T::profile('Foreign', 'Admin')), $this->other, 'ADMINISTRATOR');

    expect($this->admin->user->can('update', $drive))->toBeTrue()
        ->and($this->clerk->user->can('update', $drive))->toBeFalse()
        ->and($foreignAdmin->user->can('update', $drive))->toBeFalse();
});

it('refuses to delete a drive under any role', function (): void {
    // R5.3 enumerates seven mutating actions and deletion is not one of them;
    // cancellation plus reversal is how a drive stops being live.
    $drive = app(CreateBloodDriveAction::class)->handle($this->bank, driveDetails(), $this->admin);

    expect($this->admin->user->can('delete', $drive))->toBeFalse();
});

it('lets any verified facility staff view drives without being able to change one', function (): void {
    // Viewing is deliberately broader than mutating, the same asymmetry R5.4
    // uses for scarcity thresholds.
    $drive = app(CreateBloodDriveAction::class)->handle($this->bank, driveDetails(), $this->admin);

    expect($this->clerk->user->can('viewAny', BloodDrive::class))->toBeTrue()
        ->and($this->clerk->user->can('update', $drive))->toBeFalse();
});
