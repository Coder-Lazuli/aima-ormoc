<?php

use App\Actions\CancelBloodDriveAction;
use App\Actions\CreateBloodDriveAction;
use App\Actions\UpdateBloodDriveAction;
use App\Enums\BloodDriveAction;
use App\Models\Audit;
use App\Models\BloodDrive;
use App\Models\BloodDriveWillingDonor;
use App\Models\DonationAttempt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.3-EX9, EX10, EX12, EX13 - changing and cancelling a drive.
|
| The gates here are the requirement's own asymmetries, and each is asserted on
| its own because collapsing any pair of them would still look correct:
|
|  - schedule/venue freeze on TWO independent conditions (something linked, or
|    the drive finished) while organization partners freeze on ONE (finished);
|  - cancelling ignores links entirely while the edit above refuses them;
|  - cancelling an already-cancelled drive is a no-op, reverting an uncancelled
|    one is refused.
*/

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 3, 9, 0, 0));

    T::seedReferenceData();

    $this->bank = T::facility('Host Bank');
    $this->admin = T::staff(T::user(T::profile('Host', 'Admin')), $this->bank, 'ADMINISTRATOR');
    $this->clerk = T::staff(T::user(T::profile('Host', 'Clerk')), $this->bank, 'STAFF');
    $this->otherBank = T::facility('Other Bank');
    $this->otherAdmin = T::staff(T::user(T::profile('Other', 'Admin')), $this->otherBank, 'ADMINISTRATOR');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function mutationDriveDetails(array $overrides = []): array
{
    return [
        'start' => Carbon::create(2026, 10, 20, 8, 0, 0),
        'end' => Carbon::create(2026, 10, 20, 18, 0, 0),
        'venue_name' => 'Ormoc City Hall',
        'venue_latitude' => 11.0059,
        'venue_longitude' => 124.6075,
        'complete_address' => 'Rizal St, Ormoc City, Leyte',
        ...$overrides,
    ];
}

function mutationDrive(array $overrides = []): BloodDrive
{
    return app(CreateBloodDriveAction::class)->handle(
        test()->bank,
        mutationDriveDetails($overrides),
        test()->admin,
    );
}

/** The actions that clear `willing` rows on a schedule or venue edit (R5.3-EX12). */
function willingRowOn(BloodDrive $drive): BloodDriveWillingDonor
{
    return BloodDriveWillingDonor::factory()->create(['blood_drive_id' => $drive->getKey()]);
}

it('records a postponement and clears every willing row in one transaction', function (): void {
    // R5.3-EX12: the second half is the interesting one. A vote is for a
    // specific date, so a vote cast for the old date is not a vote for the new
    // one - leaving the row would assert otherwise.
    $drive = mutationDrive();
    $willing = willingRowOn($drive);

    $updated = app(UpdateBloodDriveAction::class)->handle(
        $drive,
        ['start' => Carbon::create(2026, 10, 27, 8, 0, 0), 'end' => Carbon::create(2026, 10, 27, 18, 0, 0)],
        $this->admin,
    );

    expect($updated->start->toDateTimeString())->toBe('2026-10-27 08:00:00')
        ->and(BloodDriveWillingDonor::query()->whereKey($willing->getKey())->exists())->toBeFalse()
        ->and($drive->timeline()->where('action', BloodDriveAction::Postponed)->count())->toBe(1);
});

it('records a venue change as VENUE_CHANGED rather than a postponement', function (): void {
    $drive = mutationDrive();

    $updated = app(UpdateBloodDriveAction::class)->handle(
        $drive,
        [
            'venue_name' => 'New Venue',
            'venue_latitude' => 11.1,
            'venue_longitude' => 124.7,
            'complete_address' => 'New Address, Ormoc City',
        ],
        $this->admin,
    );

    expect($updated->venue_name)->toBe('New Venue')
        ->and($drive->timeline()->where('action', BloodDriveAction::VenueChanged)->count())->toBe(1)
        ->and($drive->timeline()->where('action', BloodDriveAction::Postponed)->count())->toBe(0);
});

it('clears willing rows on a venue change too, since it is a different date-bound event', function (): void {
    // R5.3-EX12 names "schedule (start/end) and venue" together, so both clear.
    $drive = mutationDrive();
    $willing = willingRowOn($drive);

    app(UpdateBloodDriveAction::class)->handle($drive, [
        'venue_name' => 'New Venue',
        'venue_latitude' => 11.1,
        'venue_longitude' => 124.7,
        'complete_address' => 'New Address, Ormoc City',
    ], $this->admin);

    expect(BloodDriveWillingDonor::query()->whereKey($willing->getKey())->exists())->toBeFalse();
});

it('records an organization-partner update without clearing willing rows', function (): void {
    // R5.3-EX12 scopes the clearing to schedule and venue. Names are not
    // date-bound, so a vote survives a change of who else is involved.
    $drive = mutationDrive();
    $willing = willingRowOn($drive);

    app(UpdateBloodDriveAction::class)->handle(
        $drive,
        ['organization_partners' => ['Red Cross Ormoc']],
        $this->admin,
    );

    expect($drive->refresh()->organization_partners)->toBe(['Red Cross Ormoc'])
        ->and(BloodDriveWillingDonor::query()->whereKey($willing->getKey())->exists())->toBeTrue()
        ->and($drive->timeline()->where('action', BloodDriveAction::OrgPartnersUpdated)->count())->toBe(1);
});

it('refuses a schedule or venue edit once a donation is linked, but allows org partners', function (): void {
    // R5.3-EX12's two conditions are independent, and this proves the first:
    // a linked drive freezes its schedule and venue while organization partners
    // stay editable.
    $drive = mutationDrive();

    $donor = T::donor(T::profile());
    DonationAttempt::query()->create([
        'donor_id' => $donor->getKey(),
        'blood_bank_id' => $this->bank->getKey(),
        'from_blood_drive_id' => $drive->getKey(),
        'status' => 'WAITING_INTERVIEW',
        'started_at' => now(),
        'created_by' => $this->admin->getKey(),
        'updated_by' => $this->admin->getKey(),
        'version' => 1,
    ]);

    expect(fn () => app(UpdateBloodDriveAction::class)->handle(
        $drive,
        [
            'venue_name' => 'New Venue',
            'venue_latitude' => 11.1,
            'venue_longitude' => 124.7,
            'complete_address' => 'New Address, Ormoc City',
        ],
        $this->admin,
    ))->toThrow(ValidationException::class);

    $updated = app(UpdateBloodDriveAction::class)->handle(
        $drive,
        ['organization_partners' => ['City Sports Office']],
        $this->admin,
    );

    expect($updated->organization_partners)->toBe(['City Sports Office']);
});

it('refuses any edit once the drive has finished, including organization partners', function (): void {
    // R5.3-EX13: finished is the single freeze condition for org partners, and
    // EX12 adds "something is linked" only for schedule and venue.
    $drive = mutationDrive();

    $this->travelTo(Carbon::create(2026, 10, 21, 9, 0, 0));
    $drive = $drive->fresh();

    expect(fn () => app(UpdateBloodDriveAction::class)->handle(
        $drive,
        ['organization_partners' => ['Too Late']],
        $this->admin,
    ))->toThrow(ValidationException::class);
});

it('refuses a stale edit against the drive\'s own version', function (): void {
    // R5.3-TAC17: the compare-and-set the first-link race is guarded by.
    $drive = mutationDrive();

    app(UpdateBloodDriveAction::class)->handle($drive, [
        'venue_name' => 'New Venue',
        'venue_latitude' => 11.1,
        'venue_longitude' => 124.7,
        'complete_address' => 'New Address, Ormoc City',
    ], $this->admin);

    expect(fn () => app(UpdateBloodDriveAction::class)->handle(
        $drive->fresh(),
        [
            'venue_name' => 'Stale Venue',
            'venue_latitude' => 11.2,
            'venue_longitude' => 124.8,
            'complete_address' => 'Stale Address, Ormoc City',
        ],
        $this->admin,
        baseVersion: $drive->version,
    ))->toThrow(ValidationException::class);

    expect($drive->fresh()->venue_name)->toBe('New Venue')
        ->and($drive->timeline()->where('action', BloodDriveAction::VenueChanged)->count())->toBe(1);
});

it('bumps the version on every accepted edit', function (): void {
    $drive = mutationDrive();
    $before = $drive->version;

    $updated = app(UpdateBloodDriveAction::class)->handle(
        $drive,
        [
            'venue_name' => 'New Venue',
            'venue_latitude' => 11.1,
            'venue_longitude' => 124.7,
            'complete_address' => 'New Address, Ormoc City',
        ],
        $this->admin,
    );

    expect($updated->version)->toBe($before + 1);
});

it('cancels a drive and records CANCELLED without clearing willing rows', function (): void {
    // R5.3-EX9: cancelling blocks nothing on the linking side and clears no
    // votes. The donors voted to attend; the drive is simply off.
    $drive = mutationDrive();
    $willing = willingRowOn($drive);

    $cancelled = app(CancelBloodDriveAction::class)->cancel($drive, $this->admin);

    expect($cancelled->isCancelled())->toBeTrue()
        ->and($cancelled->cancelled_by)->toBe($this->admin->getKey())
        ->and($cancelled->cancelled_at)->not->toBeNull()
        ->and(BloodDriveWillingDonor::query()->whereKey($willing->getKey())->exists())->toBeTrue()
        ->and($drive->timeline()->where('action', BloodDriveAction::Cancelled)->count())->toBe(1);
});

it('refuses to cancel a drive once it has started, whether it is still running or has finished', function (): void {
    // Drafted R5.3 (owner direction): from its start a drive has happened and its records
    // may link to it, so it can no longer be called off.
    $drive = mutationDrive();

    $this->travelTo(Carbon::create(2026, 10, 20, 12, 0, 0));

    expect($drive->fresh()->isOngoing())->toBeTrue()
        ->and(fn () => app(CancelBloodDriveAction::class)->cancel($drive->fresh(), $this->admin))
        ->toThrow(ValidationException::class, 'has started');

    $this->travelTo(Carbon::create(2026, 10, 21, 9, 0, 0));

    expect(fn () => app(CancelBloodDriveAction::class)->cancel($drive->fresh(), $this->admin))
        ->toThrow(ValidationException::class);

    expect($drive->fresh()->isCancelled())->toBeFalse();
});

it('cancels a drive that has not started, whatever is linked to nothing yet', function (): void {
    expect(app(CancelBloodDriveAction::class)->cancel(mutationDrive(), $this->admin)->isCancelled())->toBeTrue();
});

it('lets a cancelled drive be cancelled again without a second timeline row', function (): void {
    $drive = mutationDrive();
    $action = app(CancelBloodDriveAction::class);

    $action->cancel($drive, $this->admin);
    $again = $action->cancel($drive->fresh(), $this->admin);

    expect($again->isCancelled())->toBeTrue()
        ->and($drive->timeline()->where('action', BloodDriveAction::Cancelled)->count())->toBe(1);
});

it('reverts a cancellation, clearing both columns together', function (): void {
    // R5.3-TAC7: cancelled_at and cancelled_by move as a pair.
    $drive = mutationDrive();
    $action = app(CancelBloodDriveAction::class);

    $action->cancel($drive, $this->admin);
    $reverted = $action->revert($drive->fresh(), $this->admin);

    expect($reverted->isCancelled())->toBeFalse()
        ->and($reverted->cancelled_at)->toBeNull()
        ->and($reverted->cancelled_by)->toBeNull()
        ->and($drive->timeline()->where('action', BloodDriveAction::CancellationReverted)->count())->toBe(1);
});

it('refuses to revert a drive that was never cancelled', function (): void {
    expect(fn () => app(CancelBloodDriveAction::class)->revert(mutationDrive(), $this->admin))
        ->toThrow(ValidationException::class);
});

it('refuses to revert a cancellation once the drive has started', function (): void {
    // Drafted R5.3: a drive cancelled before it began cannot be revived after its start has
    // passed, since a started drive is frozen.
    $drive = mutationDrive();

    app(CancelBloodDriveAction::class)->cancel($drive, $this->admin);

    $this->travelTo(Carbon::create(2026, 10, 20, 12, 0, 0));

    expect(fn () => app(CancelBloodDriveAction::class)->revert($drive->fresh(), $this->admin))
        ->toThrow(ValidationException::class, 'has started')
        ->and($drive->fresh()->isCancelled())->toBeTrue();

    $this->travelTo(Carbon::create(2026, 10, 21, 9, 0, 0));

    expect(fn () => app(CancelBloodDriveAction::class)->revert($drive->fresh(), $this->admin))
        ->toThrow(ValidationException::class);
});
it('refuses an edit or cancellation from plain staff or another facility\'s admin', function (): void {
    // R5.3-EX2 again, on the mutation half: the two actions are gated exactly
    // like creation is.
    $drive = mutationDrive();

    expect(fn () => app(UpdateBloodDriveAction::class)->handle(
        $drive,
        [
            'venue_name' => 'New Venue',
            'venue_latitude' => 11.1,
            'venue_longitude' => 124.7,
            'complete_address' => 'New Address, Ormoc City',
        ],
        $this->clerk,
    ))->toThrow(AuthorizationException::class);

    expect(fn () => app(UpdateBloodDriveAction::class)->handle(
        $drive,
        [
            'venue_name' => 'New Venue',
            'venue_latitude' => 11.1,
            'venue_longitude' => 124.7,
            'complete_address' => 'New Address, Ormoc City',
        ],
        $this->otherAdmin,
    ))->toThrow(AuthorizationException::class);

    expect(fn () => app(CancelBloodDriveAction::class)->cancel($drive, $this->clerk))
        ->toThrow(AuthorizationException::class);
});

it('writes no audit row for any of these actions', function (): void {
    $drive = mutationDrive();

    app(UpdateBloodDriveAction::class)->handle($drive, ['organization_partners' => ['Org']], $this->admin);
    app(CancelBloodDriveAction::class)->cancel($drive->fresh(), $this->admin);

    expect(Audit::query()->count())->toBe(0)
        ->and($drive->timeline()->count())->toBe(3);
});
