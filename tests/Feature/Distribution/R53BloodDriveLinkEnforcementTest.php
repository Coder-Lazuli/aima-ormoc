<?php

use App\Actions\StartDonationAttemptAction;
use App\Models\BloodDrive;
use App\Models\BloodDriveBsfPartner;
use App\Models\DonationAttempt;
use App\Services\BloodDriveLinkGuard;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.3 (drafted) - the guard on a donation attempt claiming a drive, and the attempt's own
| start.
|
| Participation (the host, or an accepted partner), a drive that has started, and one not
| cancelled. The attempt's own time is not held to the drive's hours: staff attest when it
| began, the system records when that is outside the window, and refuses only a start in the
| future or before the donor could have donated.
*/

beforeEach(function (): void {
    // The drive is a month out. Every "outside the window" case is therefore a
    // real distance from now, not a coincidence of the default clock.
    Carbon::setTestNow(Carbon::create(2026, 9, 29, 12, 0, 0));

    T::seedReferenceData();

    $this->bank = T::facility('Host Bank');
    $this->admin = T::staff(T::user(T::profile('Host', 'Admin')), $this->bank, 'ADMINISTRATOR');
    $this->donor = T::donor(T::profile('Donor', 'One'));

    $this->drive = BloodDrive::factory()
        ->hostedBy($this->bank)
        ->create([
            'start' => Carbon::create(2026, 10, 5, 8, 0, 0),
            'end' => Carbon::create(2026, 10, 5, 18, 0, 0),
        ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** Time is parked inside the drive's window, which is a month away. */
function insideTheDrive(): void
{
    Carbon::setTestNow(Carbon::create(2026, 10, 5, 12, 0, 0));
}

/** Starts an attempt at the host, optionally claiming a drive. */
function attemptAtHost(?int $driveId = null): DonationAttempt
{
    return app(StartDonationAttemptAction::class)
        ->handle(test()->donor, test()->bank, test()->admin, $driveId);
}

it('lets the hosting facility link an attempt to its own drive', function (): void {
    insideTheDrive();

    expect(attemptAtHost($this->drive->getKey())->from_blood_drive_id)
        ->toBe($this->drive->getKey());
});

it('lets an accepted partner facility link an attempt', function (): void {
    // R5.3-EX6/TAC4 name two participation bases: the host, and an accepted
    // partner. The partner records at its own bank, which is the staff-only
    // axis, not the drive's.
    $partner = T::facility('Partner Bank');
    $partnerAdmin = T::staff(T::user(T::profile('Partner', 'Admin')), $partner, 'ADMINISTRATOR');

    BloodDriveBsfPartner::factory()
        ->accepted()
        ->partner($partner)
        ->create(['blood_drive_id' => $this->drive->getKey()]);

    insideTheDrive();

    $attempt = app(StartDonationAttemptAction::class)
        ->handle($this->donor, $partner, $partnerAdmin, $this->drive->getKey());

    expect($attempt->from_blood_drive_id)->toBe($this->drive->getKey());
});

it('refuses a facility whose invitation is still pending', function (): void {
    // The distinction is the whole reason "accepted" is read off accepted_at: a
    // pending invitation is not a participation basis.
    $pending = T::facility('Pending Bank');
    $pendingAdmin = T::staff(T::user(T::profile('Pending', 'Admin')), $pending, 'ADMINISTRATOR');

    BloodDriveBsfPartner::factory()
        ->partner($pending)
        ->create(['blood_drive_id' => $this->drive->getKey()]);

    insideTheDrive();

    expect(fn () => app(StartDonationAttemptAction::class)
        ->handle($this->donor, $pending, $pendingAdmin, $this->drive->getKey()))
        ->toThrow(ValidationException::class);

    expect(DonationAttempt::query()->count())->toBe(0);
});

it('refuses a facility that neither hosted nor partnered', function (): void {
    $stranger = T::facility('Stranger Bank');
    $strangerAdmin = T::staff(T::user(T::profile('Stranger', 'Admin')), $stranger, 'ADMINISTRATOR');

    insideTheDrive();

    expect(fn () => app(StartDonationAttemptAction::class)
        ->handle($this->donor, $stranger, $strangerAdmin, $this->drive->getKey()))
        ->toThrow(ValidationException::class);
});

it('refuses a declined partner whose row was deleted', function (): void {
    // R5.3-AC7 makes deletion the mechanism for a decline, so the absence of a
    // row - not a status on it - is what a later link attempt runs into.
    $declined = T::facility('Declined Bank');
    $declinedAdmin = T::staff(T::user(T::profile('Declined', 'Admin')), $declined, 'ADMINISTRATOR');

    insideTheDrive();

    expect(BloodDriveBsfPartner::query()->count())->toBe(0)
        ->and(fn () => app(StartDonationAttemptAction::class)
            ->handle($this->donor, $declined, $declinedAdmin, $this->drive->getKey()))
        ->toThrow(ValidationException::class);
});

it('refuses a cancelled drive', function (): void {
    // Drafted R5.3: a cancelled drive is one that never began (cancelling closes at start),
    // so there is nothing to link to.
    $this->drive->update(['cancelled_at' => Carbon::create(2026, 9, 28, 9, 0, 0)]);

    insideTheDrive();

    expect(fn () => attemptAtHost($this->drive->getKey()))
        ->toThrow(ValidationException::class, 'cancelled');

    expect(DonationAttempt::query()->count())->toBe(0);
});

it('refuses a drive that has not started', function (): void {
    // Now is a month before the drive.
    expect(fn () => attemptAtHost($this->drive->getKey()))
        ->toThrow(ValidationException::class, 'not started');
});

it('links to a drive that is running, and to one that finished days ago', function (): void {
    insideTheDrive();

    expect(attemptAtHost($this->drive->getKey())->from_blood_drive_id)->toBe($this->drive->getKey());

    Carbon::setTestNow(Carbon::create(2026, 10, 9, 9, 0, 0));

    $other = T::donor(T::profile('Donor', 'Two'));

    expect(app(StartDonationAttemptAction::class)
        ->handle($other, $this->bank, $this->admin, $this->drive->getKey())->from_blood_drive_id)
        ->toBe($this->drive->getKey());
});

it('does not hold the attempt to the drive\'s hours, and says on the entry when it falls outside', function (): void {
    // Drafted R5.3 (owner direction): staff attest the attempt began when they say; the system
    // warns and records it, and does not refuse.
    Carbon::setTestNow(Carbon::create(2026, 10, 6, 9, 0, 0));

    $inside = app(StartDonationAttemptAction::class)->handle(
        $this->donor, $this->bank, $this->admin, $this->drive->getKey(),
        startedAt: Carbon::create(2026, 10, 5, 10, 0, 0),
    );

    $outside = app(StartDonationAttemptAction::class)->handle(
        T::donor(T::profile('Donor', 'Three')), $this->bank, $this->admin, $this->drive->getKey(),
        startedAt: Carbon::create(2026, 10, 5, 19, 30, 0),
    );

    $now = app(StartDonationAttemptAction::class)->handle(
        T::donor(T::profile('Donor', 'Four')), $this->bank, $this->admin, $this->drive->getKey(),
    );

    $applied = fn (DonationAttempt $attempt): array => $attempt->timeline()->firstOrFail()->details;

    expect($inside->started_at->equalTo(Carbon::create(2026, 10, 5, 10, 0, 0)))->toBeTrue()
        ->and($applied($inside))->not->toHaveKey('outside_drive_window')
        ->and($applied($inside))->toHaveKey('recorded_after_the_fact', true)
        ->and($outside->from_blood_drive_id)->toBe($this->drive->getKey())
        ->and($applied($outside))->toHaveKey('outside_drive_window', true)
        // began now, which is after the drive ended
        ->and($applied($now))->toHaveKey('outside_drive_window', true)
        ->and($applied($now))->not->toHaveKey('recorded_after_the_fact');
});

it('writes the stated start to the attempt and to its APPLIED entry alike', function (): void {
    $stated = Carbon::create(2026, 9, 28, 8, 15, 0);

    $attempt = app(StartDonationAttemptAction::class)->handle(
        $this->donor, $this->bank, $this->admin, startedAt: $stated,
    );

    expect($attempt->started_at->equalTo($stated))->toBeTrue()
        ->and($attempt->timeline()->firstOrFail()->occured_at->equalTo($stated))->toBeTrue();
});

it('refuses a stated start in the future', function (): void {
    expect(fn () => app(StartDonationAttemptAction::class)->handle(
        $this->donor, $this->bank, $this->admin, startedAt: now()->addMinutes(5),
    ))->toThrow(ValidationException::class, 'future');
});

it('refuses a stated start before the donor could have donated', function (): void {
    // A completed donation 96 days ago: eligible again from day 90, so six days ago.
    DonationAttempt::query()->create([
        'donor_id' => $this->donor->getKey(),
        'blood_bank_id' => $this->bank->getKey(),
        'status' => 'DONATED',
        'started_at' => now()->subDays(97),
        'ended_at' => now()->subDays(96),
        'created_by' => $this->admin->getKey(),
        'updated_by' => $this->admin->getKey(),
        'version' => 1,
    ]);

    // A start 100 days ago is before the donation itself, so inside its interval.
    expect(fn () => app(StartDonationAttemptAction::class)->handle(
        $this->donor, $this->bank, $this->admin, startedAt: now()->subDays(100),
    ))->toThrow(ValidationException::class, 'could not donate before');
});

it('lists as linkable only a drive the facility took part in that has started and was not cancelled', function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 7, 9, 0, 0));

    $other = T::facility('Other Host Bank');
    $partner = T::facility('Partner Bank');

    $finished = BloodDrive::factory()->hostedBy($this->bank)->create([
        'start' => Carbon::create(2026, 10, 3, 8, 0, 0),
        'end' => Carbon::create(2026, 10, 3, 18, 0, 0),
    ]);
    $upcoming = BloodDrive::factory()->hostedBy($this->bank)->create([
        'start' => Carbon::create(2026, 10, 9, 8, 0, 0),
        'end' => Carbon::create(2026, 10, 9, 18, 0, 0),
    ]);
    $cancelled = BloodDrive::factory()->hostedBy($this->bank)->create([
        'start' => Carbon::create(2026, 10, 6, 8, 0, 0),
        'end' => Carbon::create(2026, 10, 6, 18, 0, 0),
        'cancelled_at' => Carbon::create(2026, 10, 1, 9, 0, 0),
    ]);
    $foreign = BloodDrive::factory()->hostedBy($other)->create([
        'start' => Carbon::create(2026, 10, 6, 8, 0, 0),
        'end' => Carbon::create(2026, 10, 6, 18, 0, 0),
    ]);
    $accepted = BloodDrive::factory()->hostedBy($other)->create([
        'start' => Carbon::create(2026, 10, 6, 8, 0, 0),
        'end' => Carbon::create(2026, 10, 6, 18, 0, 0),
    ]);
    BloodDriveBsfPartner::factory()->accepted()->partner($this->bank)->create(['blood_drive_id' => $accepted->getKey()]);
    $pending = BloodDrive::factory()->hostedBy($other)->create([
        'start' => Carbon::create(2026, 10, 6, 8, 0, 0),
        'end' => Carbon::create(2026, 10, 6, 18, 0, 0),
    ]);
    BloodDriveBsfPartner::factory()->partner($this->bank)->create(['blood_drive_id' => $pending->getKey()]);

    $ids = BloodDrive::query()->linkableBy($this->bank)->pluck('id')->all();

    expect($ids)->toContain($finished->getKey(), $accepted->getKey())
        ->and($ids)->not->toContain($upcoming->getKey(), $cancelled->getKey(), $foreign->getKey(), $pending->getKey());

    // and the guard agrees, drive by drive
    $guard = app(BloodDriveLinkGuard::class);

    foreach ([$finished, $accepted] as $drive) {
        expect($guard->assertLinkable($drive->getKey(), $this->bank)->getKey())->toBe($drive->getKey());
    }

    foreach ([$upcoming, $cancelled, $foreign, $pending] as $drive) {
        expect(fn () => $guard->assertLinkable($drive->getKey(), $this->bank))->toThrow(ValidationException::class);
    }

    unset($partner);
});

it('refuses a drive that does not exist', function (): void {
    insideTheDrive();

    expect(fn () => app(BloodDriveLinkGuard::class)->assertLinkable(999_999, $this->bank))
        ->toThrow(ValidationException::class);
});
it('leaves an attempt unlinked when no drive is claimed', function (): void {
    // The nullable-column case, which is every existing R4.1 flow.
    insideTheDrive();

    expect(attemptAtHost()->from_blood_drive_id)->toBeNull();
});

it('counts a drive with a linked attempt as having links', function (): void {
    // Feeds R5.3-EX12's freeze, which reads the same "linked" definition.
    expect($this->drive->hasLinks())->toBeFalse();

    insideTheDrive();
    attemptAtHost($this->drive->getKey());

    expect($this->drive->fresh()->hasLinks())->toBeTrue();
});
