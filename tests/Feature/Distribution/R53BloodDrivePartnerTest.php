<?php

use App\Actions\CancelBloodDriveAction;
use App\Actions\CancelBloodDriveInvitationAction;
use App\Actions\CreateBloodDriveAction;
use App\Actions\InviteBloodDrivePartnerAction;
use App\Actions\RespondToBloodDriveInvitationAction;
use App\Enums\BloodDriveAction;
use App\Models\Audit;
use App\Models\BloodDrive;
use App\Models\BloodDriveTimeline;
use App\Models\Notification;
use App\Models\NotificationAudience;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.3-EX2, EX3, EX13, AC7 - partner facilities on a drive.
|
| The shape the requirement gives this feature is unusual and worth pinning: the
| `blood_drive_bsf_partners` row is DELETED on decline and on withdrawal
| (AC7), and the timeline is what remembers. So "a row exists" means "invited or
| accepted" and nothing else, and the two states are told apart by one nullable
| column.
|
| The three answers are also asymmetric about WHO decides: the host invites
| (EX2), and the partner's own administrator answers (EX3). A host admin has no
| standing to accept on someone else's behalf, which is asserted both ways.
*/

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 3, 9, 0, 0));

    T::seedReferenceData();

    $this->host = T::facility('Host Bank');
    $this->hostAdmin = T::staff(T::user(T::profile('Host', 'Admin')), $this->host, 'ADMINISTRATOR');

    $this->partner = T::facility('Partner Bank');
    $this->partnerAdmin = T::staff(T::user(T::profile('Partner', 'Admin')), $this->partner, 'ADMINISTRATOR');
    $this->partnerClerk = T::staff(T::user(T::profile('Partner', 'Clerk')), $this->partner, 'STAFF');

    $this->drive = app(CreateBloodDriveAction::class)->handle(
        $this->host,
        [
            'start' => Carbon::create(2026, 10, 20, 8, 0, 0),
            'end' => Carbon::create(2026, 10, 20, 18, 0, 0),
            'venue_name' => 'Ormoc City Hall',
            'venue_latitude' => 11.0059,
            'venue_longitude' => 124.6075,
            'complete_address' => 'Rizal St, Ormoc City, Leyte',
        ],
        $this->hostAdmin,
    );

    $this->invite = app(InviteBloodDrivePartnerAction::class);
    $this->respond = app(RespondToBloodDriveInvitationAction::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function actionsOn(BloodDrive $drive, BloodDriveAction $action): int
{
    return $drive->timeline()->where('action', $action)->count();
}

it('invites a partner as a pending row, not an accepted one', function (): void {
    $row = $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);

    // A pending row is deliberately not a participation basis for linking
    // (R5.3-TAC4), which is what makes `accepted_at` the whole of "accepted".
    expect($row->accepted_at)->toBeNull()
        ->and($row->isAccepted())->toBeFalse()
        ->and($row->partner_bsf_id)->toBe($this->partner->getKey())
        ->and(actionsOn($this->drive, BloodDriveAction::BsfInvited))->toBe(1);
});

it('does not invite a suspended facility as a partner (R3.1)', function (): void {
    DB::table('bsf_verified')->where('id', $this->partner->getKey())->update(['status' => 'SUSPENDED']);

    expect(fn () => $this->invite->handle($this->drive, $this->partner->refresh(), $this->hostAdmin))
        ->toThrow(ValidationException::class);

    expect($this->drive->partners()->count())->toBe(0);
});

it('records the invite as the host\'s row, naming the partner', function (): void {
    // R5.3-TAC9 against TAC10: the invite carries a partner_bsf_id, but it was
    // the host who recorded it, so the partner it names does not see it.
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);

    $row = $this->drive->timeline()->where('action', BloodDriveAction::BsfInvited)->sole();

    expect($row->partner_bsf_id)->toBe($this->partner->getKey())
        ->and($row->recorded_by)->toBe($this->hostAdmin->getKey());
});

it('refuses a duplicate invitation and the host inviting itself', function (): void {
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);

    expect(fn () => $this->invite->handle($this->drive, $this->partner, $this->hostAdmin))
        ->toThrow(ValidationException::class);

    expect(fn () => $this->invite->handle($this->drive, $this->host, $this->hostAdmin))
        ->toThrow(ValidationException::class);
});

it('lets the partner accept, stamping the row rather than replacing it', function (): void {
    $invited = $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);

    $accepted = $this->respond->accept($this->drive, $this->partnerAdmin);

    expect($accepted->getKey())->toBe($invited->getKey())
        ->and($accepted->isAccepted())->toBeTrue()
        ->and(actionsOn($this->drive, BloodDriveAction::InvitedBsfAccepted))->toBe(1);
});

it('makes an accepted partner a participation basis for linking', function (): void {
    // R5.3-TAC4: only an *accepted* row permits linking, so the acceptance is
    // the thing that changes what the link guard will allow.
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);

    expect($this->drive->hasAcceptedPartner($this->partner))->toBeFalse();

    $this->respond->accept($this->drive, $this->partnerAdmin);

    expect($this->drive->fresh()->hasAcceptedPartner($this->partner))->toBeTrue();
});

it('deletes the row on decline, leaving only the timeline', function (): void {
    // R5.3-AC7: the deletion IS the mechanism, and the timeline is what
    // preserves the history.
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);

    $this->respond->decline($this->drive, $this->partnerAdmin);

    expect($this->drive->partners()->count())->toBe(0)
        ->and(actionsOn($this->drive, BloodDriveAction::InvitedBsfDeclined))->toBe(1)
        ->and(actionsOn($this->drive, BloodDriveAction::BsfInvited))->toBe(1);
});

it('deletes the row on withdrawal and records it distinctly from a decline', function (): void {
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);
    $this->respond->accept($this->drive, $this->partnerAdmin);

    $this->respond->withdraw($this->drive, $this->partnerAdmin);

    expect($this->drive->partners()->count())->toBe(0)
        ->and(actionsOn($this->drive, BloodDriveAction::InvitedBsfWithdrawn))->toBe(1)
        // A withdrawal is not a decline: one refused, the other changed its mind.
        ->and(actionsOn($this->drive, BloodDriveAction::InvitedBsfDeclined))->toBe(0);
});

it('needs a fresh invitation to return after declining or withdrawing', function (): void {
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);
    $this->respond->decline($this->drive, $this->partnerAdmin);

    // R5.3-EX11 / AC7: the row was the record, and it is gone.
    expect(fn () => $this->respond->accept($this->drive, $this->partnerAdmin))
        ->toThrow(ValidationException::class);

    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);

    expect($this->drive->hasAcceptedPartner($this->partner))->toBeFalse()
        ->and($this->respond->accept($this->drive, $this->partnerAdmin)->isAccepted())->toBeTrue();
});

it('refuses to accept an invitation twice, or to withdraw an unaccepted one', function (): void {
    // R5.3-EX11's two-way rule: accept and decline answer a *pending*
    // invitation, withdraw answers an *accepted* one.
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);

    expect(fn () => $this->respond->withdraw($this->drive, $this->partnerAdmin))
        ->toThrow(ValidationException::class);

    $this->respond->accept($this->drive, $this->partnerAdmin);

    expect(fn () => $this->respond->accept($this->drive, $this->partnerAdmin))
        ->toThrow(ValidationException::class);
});

it('refuses a decline from a facility that was never invited', function (): void {
    $stranger = T::facility('Stranger Bank');

    expect(fn () => $this->respond->accept($this->drive, $this->partnerAdmin))
        ->toThrow(ValidationException::class)
        ->and(fn () => $this->respond->decline($this->drive, $this->partnerAdmin))
        ->toThrow(ValidationException::class);
});

it('gives the host admin no standing to answer on the partner\'s behalf', function (): void {
    // R5.3-EX3: the answers are the partner facility's own administrator's
    // decision, not the host's.
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);

    expect(fn () => $this->respond->accept($this->drive, $this->hostAdmin))
        ->toThrow(AuthorizationException::class);
});

it('refuses an answer from plain staff at the partner facility', function (): void {
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);

    expect(fn () => $this->respond->accept($this->drive, $this->partnerClerk))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $this->respond->decline($this->drive, $this->partnerClerk))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $this->respond->withdraw($this->drive, $this->partnerClerk))
        ->toThrow(AuthorizationException::class);
});

it('keeps partnership actions open on a cancelled drive that has not started, and closes them from the start (R5.3)', function (): void {
    // R5.3-EX8: cancellation blocks nothing here. What closes partnerships is the drive's
    // start (drafted R5.3, replacing EX13's "open at any time").
    $upcoming = app(CreateBloodDriveAction::class)->handle(
        $this->host,
        [
            'start' => Carbon::create(2026, 11, 20, 8, 0, 0),
            'end' => Carbon::create(2026, 11, 20, 18, 0, 0),
            'venue_name' => 'Ormoc City Hall',
            'venue_latitude' => 11.0059,
            'venue_longitude' => 124.6075,
            'complete_address' => 'Rizal St, Ormoc City, Leyte',
        ],
        $this->hostAdmin,
    );
    app(CancelBloodDriveAction::class)->cancel($upcoming, $this->hostAdmin);

    $this->invite->handle($upcoming->fresh(), $this->partner, $this->hostAdmin);

    expect($upcoming->fresh()->hasAcceptedPartner($this->partner))->toBeFalse()
        ->and($this->respond->accept($upcoming->fresh(), $this->partnerAdmin)->isAccepted())->toBeTrue();

    // A second drive keeps a pending invitation until it starts.
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);

    // The first drive starts: the accepted partner can no longer withdraw.
    $this->travelTo(Carbon::create(2026, 11, 20, 9, 0, 0));

    expect($upcoming->fresh()->hasStarted())->toBeTrue()
        ->and(fn () => $this->respond->withdraw($upcoming->fresh(), $this->partnerAdmin))
        ->toThrow(ValidationException::class, 'started')
        ->and($upcoming->fresh()->hasAcceptedPartner($this->partner))->toBeTrue();

    // The second drive is over: the pending invitation can be neither answered nor repeated.
    $finished = $this->drive->fresh();

    expect($finished->isFinished())->toBeTrue()
        ->and(fn () => $this->respond->accept($finished, $this->partnerAdmin))
        ->toThrow(ValidationException::class, 'started')
        ->and(fn () => $this->respond->decline($finished, $this->partnerAdmin))
        ->toThrow(ValidationException::class, 'started')
        ->and(fn () => $this->invite->handle($finished, $this->partner, $this->hostAdmin))
        ->toThrow(ValidationException::class, 'started')
        ->and($finished->partners()->count())->toBe(1)
        ->and($finished->hasAcceptedPartner($this->partner))->toBeFalse();
});
it('writes no audit row for any partnership action', function (): void {
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);
    $this->respond->accept($this->drive, $this->partnerAdmin);

    expect(Audit::query()->count())->toBe(0)
        ->and($this->drive->timeline()->count())->toBe(3);
});

/*
| R5.3 (drafted, not yet confirmed) - the host takes back an invitation nobody has answered.
*/

it('cancels an unanswered invitation: removes it, records it for the host and tells the invited facility (R5.3)', function (): void {
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);

    app(CancelBloodDriveInvitationAction::class)->handle($this->drive->fresh(), $this->partner, $this->hostAdmin);

    $row = $this->drive->timeline()->where('action', BloodDriveAction::InvitationCancelled->value)->sole();

    expect($this->drive->partners()->count())->toBe(0)
        ->and($row->partner_bsf_id)->toBe($this->partner->getKey())
        ->and($row->recorded_by)->toBe($this->hostAdmin->getKey())
        ->and(Notification::query()->whereHas('type', fn ($q) => $q->where('code', 'DRIVE_PARTNER_INVITATION_CANCELLED'))->count())->toBe(1)
        ->and(NotificationAudience::query()->where('user_id', $this->partnerAdmin->user_id)->count())->toBeGreaterThan(0);

    // The invitation is gone, so it can be answered no longer, and the facility can be invited again.
    expect(fn () => $this->respond->accept($this->drive->fresh(), $this->partnerAdmin))->toThrow(ValidationException::class);

    $this->invite->handle($this->drive->fresh(), $this->partner, $this->hostAdmin);

    expect($this->drive->partners()->count())->toBe(1);
});

it('does not cancel an accepted partnership, a missing one, or one on a drive that has started (R5.3)', function (): void {
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);
    $this->respond->accept($this->drive->fresh(), $this->partnerAdmin);

    expect(fn () => app(CancelBloodDriveInvitationAction::class)->handle($this->drive->fresh(), $this->partner, $this->hostAdmin))
        ->toThrow(ValidationException::class, 'already accepted')
        ->and($this->drive->fresh()->hasAcceptedPartner($this->partner))->toBeTrue();

    $stranger = T::facility('Never Invited');

    expect(fn () => app(CancelBloodDriveInvitationAction::class)->handle($this->drive->fresh(), $stranger, $this->hostAdmin))
        ->toThrow(ValidationException::class, 'no invitation');

    $this->travelTo(Carbon::create(2026, 10, 21, 9, 0, 0));

    expect(fn () => app(CancelBloodDriveInvitationAction::class)->handle($this->drive->fresh(), $this->partner, $this->hostAdmin))
        ->toThrow(ValidationException::class, 'started');
});

it('lets only an administrator of the hosting facility cancel an invitation (R5.3)', function (): void {
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);

    foreach ([$this->partnerAdmin, $this->partnerClerk] as $actor) {
        expect(fn () => app(CancelBloodDriveInvitationAction::class)->handle($this->drive->fresh(), $this->partner, $actor))
            ->toThrow(AuthorizationException::class);
    }

    expect($this->drive->partners()->count())->toBe(1);
});

it('keeps the cancelled invitation out of the partner\'s own history (R5.3-TAC10)', function (): void {
    $this->invite->handle($this->drive, $this->partner, $this->hostAdmin);
    app(CancelBloodDriveInvitationAction::class)->handle($this->drive->fresh(), $this->partner, $this->hostAdmin);

    $partnerSees = BloodDriveTimeline::query()->visibleTo($this->partner)->pluck('action')->map->value->all();

    expect($partnerSees)->not->toContain('INVITATION_CANCELLED')
        ->and(BloodDriveTimeline::query()->visibleTo($this->host)->pluck('action')->map->value->all())->toContain('INVITATION_CANCELLED');
});
