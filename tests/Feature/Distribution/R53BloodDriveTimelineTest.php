<?php

use App\Actions\CreateBloodDriveAction;
use App\Enums\BloodDriveAction;
use App\Models\BloodDrive;
use App\Models\BloodDriveTimeline;
use App\Models\BsfVerified;
use App\Services\BloodDriveTimelineRecorder;
use Illuminate\Support\Carbon;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.3-TAC5, TAC7, TAC8, TAC9 - the drive's own history.
|
| Four rules hold on this table, and each can fail independently of the others:
|
|  - every mutating action is recorded, in the same transaction as the change
|    (TAC5), so a drive cannot exist without the record of its existence;
|  - `recorded_by` is the acting administrator, always (TAC7/TAC8);
|  - `partner_bsf_id` is written on exactly four actions (TAC9), so it is a
|    usable filter rather than a column that is sometimes set;
|  - there is no `occured_at`, because a drive never backdates (TAC8), and the
|    unified log aliases `created_at` for this source (R7.5-TAC6).
*/

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 3, 9, 0, 0));

    T::seedReferenceData();

    $this->bank = T::facility('Host Bank');
    $this->admin = T::staff(T::user(T::profile('Host', 'Admin')), $this->bank, 'ADMINISTRATOR');
    $this->otherBank = T::facility('Partner Bank');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** The data CreateBloodDriveAction needs, with a currently-upcoming window. */
function timelineDriveDetails(array $overrides = []): array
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

function timelineHostedDrive(BsfVerified $host, $admin, array $overrides = []): BloodDrive
{
    return app(CreateBloodDriveAction::class)->handle($host, timelineDriveDetails($overrides), $admin);
}

it('records CREATED in the same transaction as the drive itself', function (): void {
    $drive = timelineHostedDrive($this->bank, $this->admin);

    $row = $drive->timeline()->sole();

    expect($row->action)->toBe(BloodDriveAction::Created)
        ->and($row->blood_drive_id)->toBe($drive->getKey())
        // R5.3-TAC7: the administrator who actually created it.
        ->and($row->recorded_by)->toBe($this->admin->getKey())
        // TAC8: the column comment says "system generated".
        ->and($row->description)->not->toBeEmpty()
        // R5.3-EX4: creation names no partner facility, so the column is null
        // rather than zero.
        ->and($row->partner_bsf_id)->toBeNull();
});

it('refuses a partner facility on an action that may not name one', function (): void {
    // R5.3-TAC9 names four actions. Any other one carrying a partner would make
    // the column an unreliable filter, so the recorder throws instead.
    $drive = timelineHostedDrive($this->bank, $this->admin);

    expect(fn () => app(BloodDriveTimelineRecorder::class)->record(
        $drive,
        BloodDriveAction::Postponed,
        $this->admin,
        $this->otherBank,
    ))->toThrow(LogicException::class);
});

it('accepts a partner facility on the four actions that may name one', function (): void {
    $drive = timelineHostedDrive($this->bank, $this->admin);
    $recorder = app(BloodDriveTimelineRecorder::class);

    foreach ([
        BloodDriveAction::BsfInvited,
        BloodDriveAction::InvitedBsfAccepted,
        BloodDriveAction::InvitedBsfDeclined,
        BloodDriveAction::InvitedBsfWithdrawn,
    ] as $action) {
        expect($recorder->record($drive, $action, $this->admin, $this->otherBank)->partner_bsf_id)
            ->toBe($this->otherBank->getKey());
    }
});

it('treats BSF_INVITED as the host\'s row even though it names a partner', function (): void {
    // R5.3 splits the two rules deliberately: TAC9 lets the invite carry a
    // partner, TAC10 lets a partner see only its own three responses. Reaching
    // for one predicate to answer both would collapse that distinction.
    expect(BloodDriveAction::BsfInvited->carriesPartnerBsf())->toBeTrue()
        ->and(BloodDriveAction::BsfInvited->isPartnerResponse())->toBeFalse()
        // Every host-side action names nobody.
        ->and(BloodDriveAction::Postponed->carriesPartnerBsf())->toBeFalse()
        ->and(BloodDriveAction::Cancelled->isPartnerResponse())->toBeFalse();
});

it('shows the host every row for its own drives', function (): void {
    $drive = timelineHostedDrive($this->bank, $this->admin);

    $rows = BloodDriveTimeline::query()
        ->visibleTo($this->bank)
        ->get()
        ->map(fn (BloodDriveTimeline $row): BloodDriveAction => $row->action)
        ->all();

    expect($rows)->toContain(BloodDriveAction::Created);
});

it('shows a partner only its own accept, decline and withdraw rows', function (): void {
    $drive = timelineHostedDrive($this->bank, $this->admin);
    $recorder = app(BloodDriveTimelineRecorder::class);

    // The host's own management, including the invite that names the partner.
    $recorder->record($drive, BloodDriveAction::Postponed, $this->admin);
    $recorder->record($drive, BloodDriveAction::Cancelled, $this->admin);
    $recorder->record($drive, BloodDriveAction::BsfInvited, $this->admin, $this->otherBank);
    // The partner's own answer.
    $recorder->record($drive, BloodDriveAction::InvitedBsfAccepted, $this->admin, $this->otherBank);

    $visible = BloodDriveTimeline::query()
        ->visibleTo($this->otherBank)
        ->get()
        ->map(fn (BloodDriveTimeline $row): BloodDriveAction => $row->action)
        ->all();

    expect($visible)->toBe([BloodDriveAction::InvitedBsfAccepted]);
});

it('keeps a partner facility out of another partner facility\'s answers', function (): void {
    $drive = timelineHostedDrive($this->bank, $this->admin);
    $thirdBank = T::facility('Third Bank');

    app(BloodDriveTimelineRecorder::class)->record(
        $drive,
        BloodDriveAction::InvitedBsfAccepted,
        $this->admin,
        $this->otherBank,
    );

    expect(BloodDriveTimeline::query()->visibleTo($thirdBank)->count())->toBe(0);
});
