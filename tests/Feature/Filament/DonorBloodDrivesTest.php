<?php

use App\Actions\CompleteDonationAction;
use App\Actions\CreateBloodDriveAction;
use App\Actions\MarkDriveWillingAction;
use App\Actions\RecordDonationDeferralAction;
use App\Actions\WithdrawDriveWillingAction;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Filament\Donor\Pages\BloodDriveCard;
use App\Filament\Donor\Pages\BloodDrives;
use App\Filament\Donor\Pages\Home;
use App\Models\BloodDrive;
use App\Models\BloodDriveBsfPartner;
use App\Models\BloodDriveWillingDonor;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Services\BloodDrives\DonorDriveRead;
use App\Services\BloodDrives\DriveWillingSweeper;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.3's donor-facing half: browsing drives, casting a willingness vote, and
| withdrawing it.
|
| The requirement's conditions are asymmetric in ways that only show up when a
| case is missing, so each is pinned separately rather than inferred from a
| neighbouring one:
|
|  - a drive is VIEWABLE regardless of eligibility; only the VOTE is gated;
|  - voting needs an active account, an upcoming drive, an uncancelled drive,
|    and eligibility by that drive's date - four separate refusals;
|  - withdrawal is allowed before the start, *including* while cancelled, but
|    not once the drive is ongoing;
|  - a second vote is a no-op, not a duplicate row.
*/

/** A donor with a typed/untyped record, an ACTIVE account, and a trusted device. */
function driveTestDonor(?string $bloodType = 'O', string $activeStatus = 'ACTIVE'): User
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'VERIFIED',
        'verified_at' => now(),
        'termsconditions_consented' => true,
        'require_pw_change' => false,
    ]);

    Donor::factory()->create([
        'profile_id' => $user->profile_id,
        'blood_type' => $bloodType,
        'rh_factor' => $bloodType === null ? null : 'POSITIVE',
    ]);

    DonorAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'active_status' => $activeStatus,
        'created_by' => $user->id, 'updated_by' => $user->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    UserTrustedDevice::query()->create([
        'user_id' => $user->id,
        'device_id' => 'drive-device-'.$user->id,
        'platform' => 'WEB',
        'trusted_at' => now(),
    ]);

    return $user->fresh();
}

/** A donor who last donated `daysAgo` days ago, so eligibility by a date is tunable. */
function driveTestDonorLastDonated(int $daysAgo): User
{
    $user = driveTestDonor();

    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $user->donor->id,
        'status' => DonationAttemptStatus::Donated->value,
        'started_at' => now()->subDays($daysAgo),
        'ended_at' => now()->subDays($daysAgo),
    ]);

    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Donated,
        'recorded_by' => $attempt->created_by,
        'occured_at' => now()->subDays($daysAgo),
    ]);

    return $user->fresh();
}

/**
 * A host facility and its administrator, for this test only.
 *
 * `blood_service_facilities.full_name` is unique, so each call needs its own
 * name. A `static` cache would survive into the next test and then fail the
 * foreign key from `blood_drives.created_by`, because RefreshDatabase has by
 * then removed the staff account it points at — so the name is sequenced
 * instead of the object being memoized.
 *
 * @return array{bank: BsfVerified, admin: BsfStaffAccount}
 */
function driveTestHost(): array
{
    static $sequence = 0;
    $sequence++;

    $bank = T::facility("Drive Host Bank {$sequence}");
    $admin = T::staff(T::user(T::profile('Drive', "Admin{$sequence}")), $bank, 'ADMINISTRATOR');

    return ['bank' => $bank, 'admin' => $admin];
}

function driveTestDrive(array $overrides = []): BloodDrive
{
    $host = driveTestHost();

    // Main (R5.3): a drive cannot be created with a start in the past. A drive that has already
    // started or finished is made as one is - announced ahead of time - and then moved back, which
    // is how it comes to be that way in life.
    $dates = array_intersect_key($overrides, ['start' => 1, 'end' => 1]);
    $past = isset($dates['start']) && $dates['start']->lessThan(now());

    $drive = app(CreateBloodDriveAction::class)->handle($host['bank'], [
        'start' => now()->addDays(30)->setTime(8, 0),
        'end' => now()->addDays(30)->setTime(18, 0),
        'venue_name' => 'Ormoc City Hall',
        'venue_latitude' => 11.0059,
        'venue_longitude' => 124.6075,
        'complete_address' => 'Rizal St, Ormoc City, Leyte',
        ...($past ? array_diff_key($overrides, $dates) : $overrides),
    ], $host['admin']);

    if ($past) {
        $drive->forceFill($dates)->saveQuietly();
    }

    return $drive->refresh();
}

it('paginates blood drives forward and back and restores the requested page', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $donor = driveTestDonor();
    $host = driveTestHost();

    for ($day = 1; $day <= 11; $day++) {
        app(CreateBloodDriveAction::class)->handle($host['bank'], [
            'start' => now()->addDays($day)->setTime(8, 0),
            'end' => now()->addDays($day)->setTime(18, 0),
            'venue_name' => sprintf('Pagination venue %02d', $day),
            'venue_latitude' => 11.0059,
            'venue_longitude' => 124.6075,
            'complete_address' => 'Rizal St, Ormoc City, Leyte',
        ], $host['admin']);
    }

    $this->actingAs($donor, 'donor');

    Livewire::test(BloodDrives::class)
        ->assertSee('Pagination venue 01')
        ->assertDontSee('Pagination venue 11')
        ->assertSee('fi-pagination', false)
        ->call('nextPage', 'page')
        ->assertSee('Pagination venue 11')
        ->assertDontSee('Pagination venue 01')
        ->call('previousPage', 'page')
        ->assertSee('Pagination venue 01')
        ->assertDontSee('Pagination venue 11');

    Livewire::withQueryParams(['page' => 2])->test(BloodDrives::class)
        ->assertSee('Pagination venue 11')
        ->assertDontSee('Pagination venue 01');
});

/** Apply a deferral to a donor the way RecordDonationDeferralAction does. */
function driveTestDefer(User $donor, DeferralSeverity $severity): Donor
{
    $donor->donor->update([
        'deferral_status' => $severity->value,
        'deferred_until' => $severity->isTemporary()
            ? now()->addDays(DeferralSeverity::TEMPORARY_DAYS)->toDateString()
            : null,
    ]);

    return $donor->donor->fresh();
}

function driveTestCastVote(User $user, BloodDrive $drive): void
{
    app(MarkDriveWillingAction::class)->handle($drive, $user);
}

/** Split "M j, Y g:i A" the way the card's date/time lines do. */
function driveCardDateParts(string $value): array
{
    if (preg_match('/^(.*\d{4})\s+(.+)$/', trim($value), $matches) === 1) {
        return [$matches[1], $matches[2]];
    }

    return [$value];
}

// --- Browsing ---

it('renders a reusable card with an escaped event title and caller attributes', function (string $phase): void {
    $donor = driveTestDonor();
    driveTestDrive();
    $drive = app(DonorDriveRead::class)->forDonor($donor)->items()[0];
    $drive['title'] = '<script>alert("title")</script>';
    $drive['phase'] = $phase;

    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $this->actingAs($donor, 'donor');
    $page = Livewire::test(BloodDrives::class);
    $schema = Schema::make($page->instance())->components([
        BloodDriveCard::make($drive)->extraAttributes(['data-testid' => 'featured-drive']),
    ]);
    $card = $this->blade('{{ $schema }}', ['schema' => $schema]);

    $card->assertSee($phase)
        ->assertSee($drive['title'])
        ->assertDontSee($drive['title'], false)
        ->assertSee('data-testid="featured-drive"', false)
        ->assertSeeInOrder(array_filter([
            'Status',
            $phase,
            'Starts',
            ...driveCardDateParts($drive['starts_at']),
            'Ends',
            ...driveCardDateParts($drive['ends_at']),
            $drive['complete_address'],
        ]));
})->with(['upcoming' => 'Upcoming', 'ongoing' => 'Ongoing']);

it('draws the mark beside the host of a drive on the donor panel card (R5.3, B99)', function (): void {
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    $drive->headedBy->forceFill(['logo_img' => 'bsf/logos/host.png'])->saveQuietly();
    $read = app(DonorDriveRead::class)->forDonor($donor)->items()[0];

    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $this->actingAs($donor, 'donor');
    $page = Livewire::test(BloodDrives::class);
    $card = $this->blade('{{ $schema }}', ['schema' => Schema::make($page->instance())->components([BloodDriveCard::make($read)])]);

    expect($read['host_initials'])->toBe($drive->headedBy->initials());
    $card->assertSee($drive->headedBy->logoUrl, false)->assertSee($read['host_name']);
});

it('lets a donor share a drive even when they cannot donate at it', function (): void {
    config(['app.url' => 'https://public.example.test']);
    $donor = driveTestDonorLastDonated(10);
    $drive = driveTestDrive();

    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $this->actingAs($donor, 'donor');

    Livewire::test(BloodDrives::class)
        ->mountAction(TestAction::make('shareDrive'.$drive->id)->schemaComponent(schema: 'content'))
        ->assertSchemaStateSet([
            'publicUrl' => "https://public.example.test/blood-drives/{$drive->id}",
            'driveReference' => (string) $drive->id,
        ])
        ->assertMountedActionModalSee(['Share this drive', 'Public drive link', 'Drive reference', 'Share to Facebook', 'Close']);
});

it('shows a donor drives regardless of eligibility, so the schedule is always visible', function (): void {
    // R5.3-EX14 gates the VOTE, not the view. A donor who cannot give for two
    // years still needs to see that drives exist and where they are.
    $ineligible = driveTestDonorLastDonated(10);
    $drive = driveTestDrive();

    $this->actingAs($ineligible, 'donor')
        ->withCookie('device_id', 'drive-device-'.$ineligible->id)
        ->get('/donor/blood-drives')
        ->assertOk()
        ->assertSee('Ormoc City Hall')
        ->assertSeeInOrder(array_filter([
            'Starts',
            ...driveCardDateParts($drive->start->format('M j, Y g:i A')),
            'Ends',
            ...driveCardDateParts($drive->end->format('M j, Y g:i A')),
            'Rizal St',
        ]))
        ->assertSee('You are not eligible to donate on this drive\'s date.')
        ->assertDontSee("I'm willing");
});

// --- Casting ---

it('lets an eligible donor mark themselves willing for an upcoming drive', function (): void {
    $donor = driveTestDonor();
    $drive = driveTestDrive();

    driveTestCastVote($donor, $drive);

    expect(BloodDriveWillingDonor::query()
        ->where('blood_drive_id', $drive->getKey())
        ->where('donor_acc_id', $donor->donorAccount->getKey())
        ->exists())->toBeTrue();
});

it('refuses a donor who donated within the 90 days before the drive', function (): void {
    $donor = driveTestDonorLastDonated(10);
    $drive = driveTestDrive();

    expect(fn () => driveTestCastVote($donor, $drive))->toThrow(ValidationException::class);
});

it('allows the same donor once 90 days have passed by the drives date', function (): void {
    // The projection is against the drive's start, not today, so a donor 10
    // days short today can still vote for a drive in 30 days' time.
    $donor = driveTestDonorLastDonated(60);
    $drive = driveTestDrive();

    driveTestCastVote($donor, $drive);

    expect(BloodDriveWillingDonor::query()->count())->toBe(1);
});

it('refuses a vote for a drive that has already started', function (): void {
    $donor = driveTestDonor();
    $drive = driveTestDrive([
        'start' => now()->subHour(),
        'end' => now()->addHours(3),
    ]);

    expect(fn () => driveTestCastVote($donor, $drive))->toThrow(ValidationException::class);
});

it('refuses a vote for a cancelled drive', function (): void {
    // R5.3 blocks NEW votes while cancelled, without deleting the ones already
    // there - so this is a refusal to add, not a clear.
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    $drive->update(['cancelled_at' => now(), 'cancelled_by' => $drive->created_by]);

    expect(fn () => driveTestCastVote($donor, $drive))->toThrow(ValidationException::class);
    expect(BloodDriveWillingDonor::query()->count())->toBe(0);
});

it('refuses a vote from a deactivated or suspended donor account', function (string $status): void {
    $donor = driveTestDonor('O', $status);
    $drive = driveTestDrive();

    expect(fn () => driveTestCastVote($donor, $drive))->toThrow(ValidationException::class);
})->with(['deactivated' => 'DEACTIVATED', 'suspended' => 'SUSPENDED']);

it('refuses a donor currently under a temporary deferral that outlasts the drive', function (): void {
    $donor = driveTestDonor();
    $donor->donor->update([
        'deferral_status' => DeferralSeverity::Temporary->value,
        'deferred_until' => now()->addDays(60)->toDateString(),
    ]);
    $drive = driveTestDrive();

    expect(fn () => driveTestCastVote($donor->fresh(), $drive))->toThrow(ValidationException::class);
});

it('refuses a permanently deferred donor even for a distant drive', function (): void {
    $donor = driveTestDonor();
    $donor->donor->update(['deferral_status' => DeferralSeverity::Permanent->value, 'deferred_until' => null]);
    $drive = driveTestDrive();

    expect(fn () => driveTestCastVote($donor->fresh(), $drive))->toThrow(ValidationException::class);
});

it('treats a repeated vote as a no-op rather than a duplicate row', function (): void {
    // The (donor_acc_id, blood_drive_id) unique index backs this up at the
    // schema level; the action must not surface that as an error to the donor.
    $donor = driveTestDonor();
    $drive = driveTestDrive();

    driveTestCastVote($donor, $drive);
    driveTestCastVote($donor, $drive);
    driveTestCastVote($donor->fresh(), $drive);

    expect(BloodDriveWillingDonor::query()->count())->toBe(1);
});

it('never lets one donor cast a vote in another donors name', function (): void {
    // The action takes the acting user, never a donor id from the request - so
    // there is no parameter through which a donor could be forged.
    $donor = driveTestDonor();
    $other = driveTestDonor();
    $drive = driveTestDrive();

    driveTestCastVote($donor, $drive);

    expect(BloodDriveWillingDonor::query()
        ->where('donor_acc_id', $other->donorAccount->getKey())
        ->exists())->toBeFalse();
});

// --- Withdrawing ---

it('lets a donor withdraw their own vote before the drive starts', function (): void {
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    driveTestCastVote($donor, $drive);

    app(WithdrawDriveWillingAction::class)->handle($drive, $donor);

    expect(BloodDriveWillingDonor::query()->count())->toBe(0);
});

it('lets a donor withdraw even while the drive is cancelled', function (): void {
    // Cancellation clears nothing (R5.3), so the vote is still there to be
    // withdrawn - and a donor who cannot attend a cancelled drive must be able
    // to say so rather than be stuck holding it.
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    driveTestCastVote($donor, $drive);
    $drive->update(['cancelled_at' => now(), 'cancelled_by' => $drive->created_by]);

    app(WithdrawDriveWillingAction::class)->handle($drive, $donor->fresh());

    expect(BloodDriveWillingDonor::query()->count())->toBe(0);
});

it('refuses a withdrawal once the drive is ongoing', function (): void {
    $donor = driveTestDonor();
    $drive = driveTestDrive([
        'start' => now()->subHour(),
        'end' => now()->addHours(3),
    ]);
    BloodDriveWillingDonor::factory()->create([
        'blood_drive_id' => $drive->getKey(),
        'donor_acc_id' => $donor->donorAccount->getKey(),
    ]);

    expect(fn () => app(WithdrawDriveWillingAction::class)->handle($drive, $donor))
        ->toThrow(ValidationException::class);

    expect(BloodDriveWillingDonor::query()->count())->toBe(1);
});

it('refuses a withdrawal once the drive has finished', function (): void {
    $donor = driveTestDonor();
    $drive = driveTestDrive(['start' => now()->subDays(3), 'end' => now()->subDays(2)]);
    BloodDriveWillingDonor::factory()->create([
        'blood_drive_id' => $drive->getKey(),
        'donor_acc_id' => $donor->donorAccount->getKey(),
    ]);

    expect(fn () => app(WithdrawDriveWillingAction::class)->handle($drive, $donor))
        ->toThrow(ValidationException::class);
});

it('withdraws only the acting donors vote, leaving everyone elses alone', function (): void {
    $donor = driveTestDonor();
    $other = driveTestDonor();
    $drive = driveTestDrive();
    driveTestCastVote($donor, $drive);
    driveTestCastVote($other, $drive);

    app(WithdrawDriveWillingAction::class)->handle($drive, $donor);

    expect(BloodDriveWillingDonor::query()->pluck('donor_acc_id')->all())
        ->toBe([$other->donorAccount->getKey()]);
});

it('is a no-op when the donor has no vote on the drive', function (): void {
    $donor = driveTestDonor();
    $drive = driveTestDrive();

    app(WithdrawDriveWillingAction::class)->handle($drive, $donor);

    expect(BloodDriveWillingDonor::query()->count())->toBe(0);
});

// --- Voting through the page ---

it('casts and withdraws a vote through debounced donor drive buttons', function (string $pageClass): void {
    $donor = driveTestDonor();
    $drive = driveTestDrive();

    $this->actingAs($donor, 'donor')
        ->withCookie('device_id', 'drive-device-'.$donor->id)
        ->get('/donor/blood-drives')
        ->assertOk();

    $assertDebouncedButton = function (string $html, string $actionName): void {
        $document = new DOMDocument;
        @$document->loadHTML($html, LIBXML_NONET);
        $buttons = [];

        foreach ($document->getElementsByTagName('button') as $button) {
            if (str_contains($button->getAttribute('wire:click.debounce.500ms'), $actionName)) {
                $buttons[] = $button;
            }
        }

        expect($buttons)->not->toBeEmpty();

        foreach ($buttons as $button) {
            expect($button->hasAttribute('wire:click'))->toBeFalse();
            expect($button->getAttribute('wire:loading.attr'))->toBe('disabled');
        }
    };

    $page = Livewire::test($pageClass)
        ->assertSee("I'm willing");
    $assertDebouncedButton($page->html(), 'markWilling'.$drive->getKey());

    $page
        ->callAction(TestAction::make('markWilling'.$drive->getKey())->schemaComponent(schema: 'content'))
        ->assertSee('Withdraw')
        ->assertDontSee("I'm willing")
        ->assertNotified();

    expect(BloodDriveWillingDonor::query()->count())->toBe(1);

    $page = Livewire::test($pageClass);
    $assertDebouncedButton($page->html(), 'withdrawWilling'.$drive->getKey());

    $page
        ->callAction(TestAction::make('withdrawWilling'.$drive->getKey())->schemaComponent(schema: 'content'))
        ->assertSee("I'm willing")
        ->assertNotified();

    expect(BloodDriveWillingDonor::query()->count())->toBe(0);
})->with([
    'blood drives' => [BloodDrives::class],
    'home' => [Home::class],
]);

// --- The eligibility sweep (R5.3-EX15) ---

it('refuses a Filament willingness action when the drive was cancelled after rendering', function (): void {
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    $this->actingAs($donor, 'donor')
        ->withCookie('device_id', 'drive-device-'.$donor->id)
        ->get('/donor/blood-drives')
        ->assertOk();
    $page = Livewire::test(BloodDrives::class)->assertSee("I'm willing");
    $drive->update(['cancelled_at' => now(), 'cancelled_by' => $drive->created_by]);

    // Resolving the rendered action rebuilds the schema: the cancelled drive
    // and its vote action disappear before a vote can be submitted.
    $page->callAction(TestAction::make('markWilling'.$drive->getKey())->schemaComponent(schema: 'content'))
        ->assertDontSee("I'm willing")
        ->assertDontSee('Ormoc City Hall');

    expect(BloodDriveWillingDonor::query()->count())->toBe(0);
});

it('sweeps a stale vote after a donation, keeping the drive the donor donated at', function (): void {
    // The exception in R5.3-EX15: clearing the vote for the drive the donor just
    // donated at would erase a FULFILLED one and make the host's live headcount
    // drop at the exact moment the donation happens.
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    $other = driveTestDrive(['venue_name' => 'Second Drive']);

    driveTestCastVote($donor, $drive);
    driveTestCastVote($donor, $other);

    // Donate at the FIRST drive. That donation makes the donor ineligible for
    // every other not-yet-finished drive, but not retroactively for this one.
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->donor->id,
        'from_blood_drive_id' => $drive->getKey(),
        'status' => DonationAttemptStatus::Donated->value,
        'started_at' => now(),
        'ended_at' => now(),
    ]);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Donated,
        'recorded_by' => $attempt->created_by,
        'occured_at' => now(),
    ]);

    app(DriveWillingSweeper::class)
        ->afterDonation($donor->donor, $drive->getKey());

    expect(BloodDriveWillingDonor::query()->where('blood_drive_id', $drive->getKey())->exists())->toBeTrue()
        ->and(BloodDriveWillingDonor::query()->where('blood_drive_id', $other->getKey())->exists())->toBeFalse();
});

it('sweeps every not-yet-finished drive after a deferral, including the one it happened at', function (): void {
    // R5.3-EX15 gives DEFERRED no exception at all: a donor deferred at a drive
    // genuinely is not donating there after all.
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    driveTestCastVote($donor, $drive);

    app(DriveWillingSweeper::class)
        ->afterDeferral(driveTestDefer($donor, DeferralSeverity::Temporary));

    expect(BloodDriveWillingDonor::query()->count())->toBe(0);
});

it('tells the donor nothing when a vote is removed (R5.3)', function (): void {
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    driveTestCastVote($donor, $drive);
    $before = Notification::query()->count();

    app(DriveWillingSweeper::class)
        ->afterDeferral(driveTestDefer($donor, DeferralSeverity::Temporary));

    expect(BloodDriveWillingDonor::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe($before);
});

it('removes every outstanding vote outright for a permanent deferral', function (): void {
    $donor = driveTestDonor();
    $upcoming = driveTestDrive(['venue_name' => 'A']);
    $ongoing = driveTestDrive([
        'venue_name' => 'B',
        'start' => now()->subHour(),
        'end' => now()->addHours(2),
    ]);

    driveTestCastVote($donor, $upcoming);

    // The ongoing drive's row is written directly: a donor cannot vote for it
    // now, but they could have voted before it started, and EX15's scope is
    // "not yet finished" precisely so that row is swept too.
    BloodDriveWillingDonor::factory()->create([
        'blood_drive_id' => $ongoing->getKey(),
        'donor_acc_id' => $donor->donorAccount->getKey(),
    ]);

    app(DriveWillingSweeper::class)
        ->afterDeferral(driveTestDefer($donor, DeferralSeverity::Permanent));

    expect(BloodDriveWillingDonor::query()->count())->toBe(0);
});

it('leaves votes on finished drives alone', function (): void {
    $donor = driveTestDonor();
    $finished = driveTestDrive(['start' => now()->subDays(5), 'end' => now()->subDays(4)]);
    BloodDriveWillingDonor::factory()->create([
        'blood_drive_id' => $finished->getKey(),
        'donor_acc_id' => $donor->donorAccount->getKey(),
    ]);

    app(DriveWillingSweeper::class)
        ->afterDeferral(driveTestDefer($donor, DeferralSeverity::Permanent));

    expect(BloodDriveWillingDonor::query()->count())->toBe(1);
});

it('leaves votes on cancelled drives subject to the same sweep as uncancelled ones', function (): void {
    // Cancellation is not a reason to keep a vote the donor is no longer
    // eligible for - EX15 scopes on "not yet finished", explicitly regardless
    // of cancellation.
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    driveTestCastVote($donor, $drive);
    $drive->update(['cancelled_at' => now(), 'cancelled_by' => $drive->created_by]);

    app(DriveWillingSweeper::class)
        ->afterDeferral(driveTestDefer($donor, DeferralSeverity::Permanent));

    expect(BloodDriveWillingDonor::query()->count())->toBe(0);
});

it('does not sweep a vote the donor is still eligible for', function (): void {
    // A TEMPORARY deferral that has already expired leaves the donor eligible,
    // so the sweep must recompute rather than delete on sight.
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    driveTestCastVote($donor, $drive);

    $donor->donor->update([
        'deferral_status' => DeferralSeverity::Temporary->value,
        'deferred_until' => now()->subDay()->toDateString(),
    ]);

    app(DriveWillingSweeper::class)
        ->afterDeferral($donor->donor->fresh());

    expect(BloodDriveWillingDonor::query()->count())->toBe(1);
});

// --- The sweep is wired to the real donation paths ---

it('sweeps when staff record a deferral', function (): void {
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    driveTestCastVote($donor, $drive);

    $bank = T::facility('Deferral Bank');
    $admin = T::staff(T::user(T::profile('Def', 'Admin')), $bank, 'ADMINISTRATOR');
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->donor->id,
        'blood_bank_id' => $bank->getKey(),
        'status' => DonationAttemptStatus::WaitingCheckup->value,
        'started_at' => now(),
    ]);

    app(RecordDonationDeferralAction::class)->handle(
        $attempt,
        DeferralSeverity::Temporary,
        'Sentinel deferral reason.',
        $admin,
        person: ppl('Dr I', facilityId: (int) $bank->getKey()),
    );

    expect(BloodDriveWillingDonor::query()->count())->toBe(0);
});

it('sweeps through CompleteDonationAction, keeping the drive the donation was made at', function (): void {
    // The wiring is the thing under test, not the sweeper: this is the only
    // production caller that passes a from_blood_drive_id through, and it is the
    // branch R5.3-EX15's exception exists for. Calling DriveWillingSweeper
    // directly would not catch a dropped argument.
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    $other = driveTestDrive(['venue_name' => 'Second Drive']);
    driveTestCastVote($donor, $drive);
    driveTestCastVote($donor, $other);

    $bank = T::facility('Completion Bank');
    $admin = T::staff(T::user(T::profile('Comp', 'Admin')), $bank, 'ADMINISTRATOR');
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->donor->id,
        'blood_bank_id' => $bank->getKey(),
        'from_blood_drive_id' => $drive->getKey(),
        'status' => DonationAttemptStatus::WaitingPhlebotomy->value,
        'started_at' => now(),
        // Recorded at initial screening; completion cross-checks the collected
        // unit against it, so the fixture has to carry a real type.
        'blood_type' => 'O',
        'rh_factor' => 'POSITIVE',
    ]);

    app(CompleteDonationAction::class)->handle(
        $attempt,
        [
            'collected_by' => ppl('Dr C', facilityId: (int) $bank->getKey()),
            'blood_type' => 'O',
            'rh_factor' => 'POSITIVE',
            'anticoagulant' => 'CPDA_1',
            'collection_path' => 'PROCESSING',
            'volume_ml' => 450,
            'min_temp_c' => 2,
            'max_temp_c' => 6,
        ],
        $admin,
    );

    expect(BloodDriveWillingDonor::query()->where('blood_drive_id', $drive->getKey())->exists())->toBeTrue()
        ->and(BloodDriveWillingDonor::query()->where('blood_drive_id', $other->getKey())->exists())->toBeFalse();
});

it('leaves an inactive donors vote in place rather than deleting it', function (): void {
    // EX16 says a deactivated/suspended/blocked donor's row is "neither deleted
    // nor cleared, just excluded". A sweep that ran its eligibility recompute
    // over an inactive donor would answer "ineligible" for every drive and
    // destroy exactly the rows that must survive the account coming back.
    $donor = driveTestDonor('O', 'DEACTIVATED');
    $drive = driveTestDrive();
    BloodDriveWillingDonor::factory()->create([
        'blood_drive_id' => $drive->getKey(),
        'donor_acc_id' => $donor->donorAccount->getKey(),
    ]);

    app(DriveWillingSweeper::class)->afterDeferral(driveTestDefer($donor, DeferralSeverity::Permanent));

    expect(BloodDriveWillingDonor::query()->count())->toBe(1);
});

it('counts a returning donors vote again with no re-vote, then excludes it once more', function (): void {
    // The restoration half of EX16, and the reason the row is excluded rather
    // than deleted: a reversible self-deactivation must not cost the donor their
    // place in the host's headcount.
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    driveTestCastVote($donor, $drive);

    $account = $donor->donorAccount;
    expect($drive->willingDonorCount())->toBe(1);

    $account->update(['active_status' => 'DEACTIVATED']);
    expect($drive->fresh()->willingDonorCount())->toBe(0)
        ->and(BloodDriveWillingDonor::query()->count())->toBe(1);

    $account->update(['active_status' => 'ACTIVE']);
    expect($drive->fresh()->willingDonorCount())->toBe(1)
        ->and(BloodDriveWillingDonor::query()->count())->toBe(1);
});

// --- Privacy: a vote is the donor's own ---

it('never exposes a donor identity through the drive page', function (): void {
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    driveTestCastVote($donor, $drive);

    $response = $this->actingAs($donor, 'donor')
        ->withCookie('device_id', 'drive-device-'.$donor->id)
        ->get('/donor/blood-drives')
        ->assertOk();

    // Only the acting donor's own vote may be reflected back, and only as a
    // boolean. Another donor's account id must never appear.
    $other = driveTestDonor();
    expect($response->getContent())->not->toContain($other->donorAccount->getKey());
});

it('hides cancelled drives from the donor list instead of showing them', function (): void {
    $donor = driveTestDonor();
    $drive = driveTestDrive();
    $drive->update(['cancelled_at' => now(), 'cancelled_by' => $drive->created_by]);

    $this->actingAs($donor, 'donor')
        ->withCookie('device_id', 'drive-device-'.$donor->id)
        ->get('/donor/blood-drives')
        ->assertOk()
        ->assertDontSee('Ormoc City Hall')
        ->assertDontSee('Cancelled');
});

it('shows a drives host and accepted partners to any donor', function (): void {
    $donor = driveTestDonor();
    $drive = driveTestDrive();

    $partnerBsf = T::facility('Partner Blood Bank');
    BloodDriveBsfPartner::create([
        'blood_drive_id' => $drive->getKey(),
        'partner_bsf_id' => $partnerBsf->getKey(),
        'invited_at' => now(),
        'accepted_at' => now(),
    ]);

    $this->actingAs($donor, 'donor')
        ->withCookie('device_id', 'drive-device-'.$donor->id)
        ->get('/donor/blood-drives')
        ->assertOk()
        ->assertSee('Ormoc City Hall')
        ->assertSee('Rizal St')
        ->assertSee('Partner Blood Bank');
});

it('caps organization partner badges at three with a remainder chip', function (): void {
    $donor = driveTestDonor();
    driveTestDrive(['organization_partners' => [
        'First Partner', 'Second Partner', 'Third Partner', 'Fourth Partner',
    ]]);

    $this->actingAs($donor, 'donor')
        ->withCookie('device_id', 'drive-device-'.$donor->id)
        ->get('/donor/blood-drives')
        ->assertOk()
        ->assertSee('Organization partners')
        ->assertSee('First Partner')
        ->assertSee('Second Partner')
        ->assertSee('Third Partner')
        ->assertSee('+1 more')
        ->assertDontSee('Fourth Partner');
});
