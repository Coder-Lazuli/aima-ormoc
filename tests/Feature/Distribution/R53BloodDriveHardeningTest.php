<?php

use App\Actions\CancelBloodDriveAction;
use App\Actions\CreateBloodDriveAction;
use App\Actions\InviteBloodDrivePartnerAction;
use App\Actions\RespondToBloodDriveInvitationAction;
use App\Actions\StartDonationAttemptAction;
use App\Actions\UpdateBloodDriveAction;
use App\Enums\BloodDriveAction;
use App\Enums\DonorAccountStatus;
use App\Models\DonorAccount;
use App\Models\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.3 - each drive notice says what actually happened, and a schedule/venue
| edit cannot slip past a first link.
*/

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 3, 9, 0, 0));

    T::seedReferenceData();

    $this->bank = T::facility('Host Bank');
    $this->admin = T::staff(T::user(T::profile('Host', 'Admin')), $this->bank, 'ADMINISTRATOR');

    $this->details = [
        'start' => Carbon::create(2026, 11, 20, 8, 0, 0),
        'end' => Carbon::create(2026, 11, 20, 18, 0, 0),
        'venue_name' => 'Ormoc City Hall',
        'venue_latitude' => 11.0059,
        'venue_longitude' => 124.6075,
        'complete_address' => 'Rizal St, Ormoc City, Leyte',
    ];

    // One reachable donor, so donor-facing notices have an audience.
    $profile = T::profile('Reached');
    T::donor($profile);
    DonorAccount::factory()->create([
        'user_id' => T::user($profile)->id,
        'active_status' => DonorAccountStatus::Active->value,
    ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function lastMessageFor(string $code): string
{
    return Notification::query()
        ->whereHas('type', fn ($query) => $query->where('code', $code))
        ->latest('id')
        ->firstOrFail()
        ->notification['message'];
}

it('words a cancellation, a reversal and a change as what they are, not as "coming up" (R5.3-AC2, AC3)', function (): void {
    $drive = app(CreateBloodDriveAction::class)->handle($this->bank, $this->details, $this->admin);

    expect(lastMessageFor('DRIVE_REMINDER'))->toContain('is coming up');

    app(CancelBloodDriveAction::class)->cancel($drive->fresh(), $this->admin);
    expect(lastMessageFor('DRIVE_CANCELLED'))->toContain('has been cancelled')->not->toContain('coming up');

    app(CancelBloodDriveAction::class)->revert($drive->fresh(), $this->admin);
    expect(lastMessageFor('DRIVE_CANCELLATION_REVERTED'))->toContain('reverted')->not->toContain('coming up');

    app(UpdateBloodDriveAction::class)->handle($drive->fresh(), [
        'start' => Carbon::create(2026, 11, 25, 8),
        'end' => Carbon::create(2026, 11, 25, 18),
    ], $this->admin);
    expect(lastMessageFor('DRIVE_RESCHEDULED'))->toContain('has changed')->toContain('Nov 25, 2026');
});

it('names the facility and the outcome in partner notices (R5.3-AC4, AC5)', function (): void {
    $partner = T::facility('Partner Bank');
    $partnerAdmin = T::staff(T::user(T::profile('Partner', 'Admin')), $partner, 'ADMINISTRATOR');
    $drive = app(CreateBloodDriveAction::class)->handle($this->bank, $this->details, $this->admin);

    app(InviteBloodDrivePartnerAction::class)->handle($drive, $partner, $this->admin);
    expect(lastMessageFor('DRIVE_PARTNER_INVITED'))->toContain('Host Bank')->toContain('invited your facility');

    app(RespondToBloodDriveInvitationAction::class)->accept($drive->fresh(), $partnerAdmin);
    expect(lastMessageFor('DRIVE_PARTNER_ACCEPTED'))->toContain('Partner Bank')->toContain('accepted');

    app(RespondToBloodDriveInvitationAction::class)->withdraw($drive->fresh(), $partnerAdmin);
    expect(lastMessageFor('DRIVE_PARTNER_WITHDRAWN'))->toContain('Partner Bank')->toContain('withdrew');
});

it('bumps the drive version when the first donation links to it (R5.3-TAC17)', function (): void {
    $drive = app(CreateBloodDriveAction::class)->handle($this->bank, $this->details, $this->admin);
    $before = $drive->fresh()->version;

    Carbon::setTestNow($this->details['start']->copy()->addHour());
    $donor = T::donor(T::profile('Linked', 'Donor'));
    app(StartDonationAttemptAction::class)->handle($donor, $this->bank, $this->admin, fromBloodDriveId: $drive->getKey());

    expect($drive->fresh()->version)->toBe($before + 1);

    // A second link is not "the first": the version stays put.
    $second = T::donor(T::profile('Second', 'Donor'));
    app(StartDonationAttemptAction::class)->handle($second, $this->bank, $this->admin, fromBloodDriveId: $drive->getKey());

    expect($drive->fresh()->version)->toBe($before + 1);
});

it('refuses a schedule edit that raced a first link and read the old version (R5.3-TAC17)', function (): void {
    $drive = app(CreateBloodDriveAction::class)->handle($this->bank, $this->details, $this->admin);
    $stale = $drive->fresh()->version;

    Carbon::setTestNow($this->details['start']->copy()->addHour());
    $donor = T::donor(T::profile('Racer', 'Donor'));
    app(StartDonationAttemptAction::class)->handle($donor, $this->bank, $this->admin, fromBloodDriveId: $drive->getKey());

    expect(fn () => app(UpdateBloodDriveAction::class)->handle($drive, [
        'venue_name' => 'Somewhere Else',
    ], $this->admin, baseVersion: $stale))->toThrow(ValidationException::class);

    expect($drive->fresh()->venue_name)->toBe('Ormoc City Hall');
});

it('records each kind of change as its own timeline entry (R5.3-TAC5)', function (): void {
    $drive = app(CreateBloodDriveAction::class)->handle($this->bank, $this->details, $this->admin);

    app(UpdateBloodDriveAction::class)->handle($drive->fresh(), [
        'start' => Carbon::create(2026, 11, 22, 8),
        'end' => Carbon::create(2026, 11, 22, 18),
        'venue_name' => 'New Hall',
    ], $this->admin);

    $actions = $drive->timeline()->pluck('action')->all();

    expect($actions)->toContain(BloodDriveAction::Postponed, BloodDriveAction::VenueChanged);
});

it('judges a lone new end against the drive\'s own start (R5.3-EX12)', function (): void {
    $drive = app(CreateBloodDriveAction::class)->handle($this->bank, $this->details, $this->admin);

    app(UpdateBloodDriveAction::class)->handle($drive->fresh(), ['end' => Carbon::create(2026, 11, 20, 20)], $this->admin);
    expect($drive->fresh()->end->hour)->toBe(20);

    expect(fn () => app(UpdateBloodDriveAction::class)->handle($drive->fresh(), ['end' => Carbon::create(2026, 11, 20, 7)], $this->admin))
        ->toThrow(ValidationException::class);
});
