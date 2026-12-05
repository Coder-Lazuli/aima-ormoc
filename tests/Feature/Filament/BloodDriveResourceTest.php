<?php

use App\Actions\CancelBloodDriveAction;
use App\Actions\CancelBloodDriveInvitationAction;
use App\Actions\CreateBloodDriveAction;
use App\Actions\InviteBloodDrivePartnerAction;
use App\Actions\RespondToBloodDriveInvitationAction;
use App\Actions\UpdateBloodDriveAction;
use App\Enums\BsfStaffRole;
use App\Enums\DonorAccountStatus;
use App\Filament\Facility\Resources\BloodDrives\Pages\CreateBloodDrive;
use App\Filament\Facility\Resources\BloodDrives\Pages\ListBloodDrives;
use App\Filament\Facility\Resources\BloodDrives\Pages\ViewBloodDrive;
use App\Filament\Facility\Resources\BloodDrives\RelationManagers\DriveTimelineRelationManager;
use App\Models\BloodDrive;
use App\Models\BloodDriveWillingDonor;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Models\DonorAccount;
use App\Models\UserTrustedDevice;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.3 - the drive screens themselves.
|
| The domain rules are proved in the R53* domain tests. What is proved here is
| that the surface exists, is scoped to the right facilities, and does not offer
| a control the domain would refuse. The last part matters: hiding the host's
| actions from a partner, and hiding cancellation from a finished drive, are
| asserted against the rendered output so a merely-permissive policy still fails.
*/

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 3, 9, 0, 0));

    T::seedReferenceData();

    $this->bank = T::facility('Host Bank');
    $this->admin = T::staff(T::user(T::profile('Host', 'Admin')), $this->bank, BsfStaffRole::Administrator->value);
    $this->clerk = T::staff(T::user(T::profile()), $this->bank, BsfStaffRole::Staff->value);

    $this->partner = T::facility('Partner Bank');
    $this->partnerAdmin = T::staff(T::user(T::profile('Partner', 'Admin')), $this->partner, BsfStaffRole::Administrator->value);

    // A facility with no relationship to the drive at all, which must see
    // nothing of it.
    $this->stranger = T::facility('Stranger Bank');
    $this->strangerAdmin = T::staff(T::user(T::profile()), $this->stranger, BsfStaffRole::Administrator->value);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function asFacility($staff, BsfVerified $tenant): void
{
    Auth::guard('facility')->login($staff->user);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($tenant);
}

function surfaceDrive(BsfVerified $host, $admin, array $overrides = []): BloodDrive
{
    $start = $overrides['start'] ?? Carbon::create(2026, 11, 20, 8, 0, 0);

    return app(CreateBloodDriveAction::class)->handle($host, [
        'venue_name' => 'Ormoc City Hall',
        'venue_latitude' => 11.0059,
        'venue_longitude' => 124.6075,
        'complete_address' => 'Rizal St, Ormoc City, Leyte',
        ...$overrides,
        'start' => $start,
        'end' => $start->copy()->addHours(8),
    ], $admin);
}

it('lists a drive the signed-in facility hosts', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);

    asFacility($this->admin, $this->bank);

    Livewire::test(ListBloodDrives::class)
        ->assertCanSeeTableRecords([$drive]);
});

it('lists a drive the signed-in facility has merely been invited to', function (): void {
    // R5.3-TAC10 gives a partner a real view of the drive it partners on, so an
    // invitation is enough to make the drive appear - before it is accepted.
    $drive = surfaceDrive($this->bank, $this->admin);
    app(InviteBloodDrivePartnerAction::class)->handle($drive, $this->partner, $this->admin);

    asFacility($this->partnerAdmin, $this->partner);

    Livewire::test(ListBloodDrives::class)
        ->assertCanSeeTableRecords([$drive]);
});

it('hides a drive from a facility with no relationship to it', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);

    asFacility($this->strangerAdmin, $this->stranger);

    Livewire::test(ListBloodDrives::class)
        ->assertCanNotSeeTableRecords([$drive]);
});

it('creates a drive through the action, so the CREATED history entry is written', function (): void {
    // The reason this page is not a plain model write: a drive created without
    // its CREATED timeline row is a drive the log says never existed.
    asFacility($this->admin, $this->bank);

    Livewire::test(CreateBloodDrive::class)
        ->fillForm([
            'start' => '2026-11-20 08:00',
            'end' => '2026-11-20 18:00',
            'venue_name' => 'Ormoc City Hall',
            'venue_latitude' => 11.0059,
            'venue_longitude' => 124.6075,
            'complete_address' => 'Rizal St, Ormoc City, Leyte',
            'organization_partners' => ['Red Cross'],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $drive = BloodDrive::query()->sole();

    expect($drive->headed_by_verified_bsf)->toBe($this->bank->getKey())
        ->and($drive->created_by)->toBe($this->admin->getKey())
        ->and($drive->timeline()->sole()->action->value)->toBe('CREATED');
});

it('stores an optional cover photo on create and lets the host change or remove it before the drive starts, each change on the timeline (R5.3, B187)', function (): void {
    $drive = app(CreateBloodDriveAction::class)->handle($this->bank, [
        ...scheduleFormData(),
        'banner_path' => 'blood-drives/banners/first.png',
    ], $this->admin);

    expect($drive->banner_path)->toBe('blood-drives/banners/first.png')
        ->and($drive->banner_url)->toBe(asset('storage/blood-drives/banners/first.png'));

    asFacility($this->admin, $this->bank);

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertActionVisible(TestAction::make('banner'));

    app(UpdateBloodDriveAction::class)->handle(
        $drive,
        ['banner_path' => 'blood-drives/banners/replaced.webp'],
        $this->admin,
        (int) $drive->version,
    );

    expect($drive->fresh()->banner_path)->toBe('blood-drives/banners/replaced.webp')
        ->and($drive->timeline()->where('action', 'BANNER_CHANGED')->count())->toBe(1);

    // Saving the same photo again changes nothing, so records nothing; removing it does.
    app(UpdateBloodDriveAction::class)->handle($drive->fresh(), ['banner_path' => 'blood-drives/banners/replaced.webp'], $this->admin, (int) $drive->fresh()->version);
    app(UpdateBloodDriveAction::class)->handle($drive->fresh(), ['banner_path' => null], $this->admin, (int) $drive->fresh()->version);

    expect($drive->fresh()->banner_url)->toBeNull()
        ->and($drive->timeline()->where('action', 'BANNER_CHANGED')->count())->toBe(2);
});

it('refuses a drive whose window ends before it starts', function (): void {
    asFacility($this->admin, $this->bank);

    Livewire::test(CreateBloodDrive::class)
        ->fillForm([
            'start' => '2026-11-20 08:00',
            'end' => '2026-11-20 08:00',
            'venue_name' => 'Ormoc City Hall',
            'venue_latitude' => 11.0059,
            'venue_longitude' => 124.6075,
            'complete_address' => 'Rizal St, Ormoc City, Leyte',
        ])
        ->call('create')
        ->assertHasFormErrors();
});

it('refuses a drive with no pin, since a drive with no location is unusable', function (): void {
    // R3.6: the pin sets the coordinates, so an absent one is not a default -
    // it is a drive nobody could find.
    asFacility($this->admin, $this->bank);

    Livewire::test(CreateBloodDrive::class)
        ->fillForm([
            'start' => '2026-11-20 08:00',
            'end' => '2026-11-20 18:00',
            'venue_name' => 'Ormoc City Hall',
            'complete_address' => 'Rizal St, Ormoc City, Leyte',
        ])
        ->call('create')
        ->assertHasFormErrors(['venue_latitude', 'venue_longitude']);
});

it('groups drive details into overview and partner tabs, with the drive and records in two columns', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin, ['organization_partners' => ['City Sports Office']]);

    asFacility($this->admin, $this->bank);

    $page = Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertSee('City Sports Office')
        ->assertSeeLivewire(DriveTimelineRelationManager::class);

    $tabs = collect($page->instance()->getSchema('infolist')->getComponents())
        ->first(fn ($component): bool => $component instanceof Tabs)
        ->getChildSchema()->getComponents();

    expect(collect($tabs)->map->getLabel()->all())->toBe(['Overview', 'Partners', 'History']);

    $expectedSections = [
        ['Drive', 'Records'],
        ['Partner facilities', 'Invited facilities', 'Organization partners'],
        [],
    ];

    $expectedColumns = [
        [2, 2],
        [1, 1, 1],
        [],
    ];

    foreach ($tabs as $index => $tab) {
        expect($tab->getColumns('lg'))->toBe(1);

        $sections = collect($tab->getChildSchema()->getComponents())
            ->filter(fn ($component): bool => $component instanceof Section)
            ->values();

        expect($sections->map->getHeading()->values()->all())->toBe($expectedSections[$index]);

        foreach ($sections as $sectionIndex => $section) {
            expect($section->getColumns('lg'))->toBe($expectedColumns[$index][$sectionIndex]);
        }
    }

    $timeline = collect($tabs[2]->getChildSchema()->getFlatComponents())
        ->first(fn ($component): bool => $component instanceof \Filament\Schemas\Components\Livewire);

    expect($timeline?->getComponent())->toBe(DriveTimelineRelationManager::class);

    $stats = $page->instance()->getSchema('infolist')->getComponent('drive-stats');

    expect($stats)->toBeInstanceOf(Grid::class);
    expect($stats->getColumns('default'))->toBe(1);
    expect($stats->getColumns('md'))->toBe(3);
    expect(collect($stats->getChildSchema()->getComponents())->map->getLabel()->all())
        ->toBe(['Willing donors', 'Partner facilities', 'Pending invitations']);
});

it('shows zero planning counts and links the facility stats to the partners tab', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);

    asFacility($this->admin, $this->bank);

    $page = Livewire::withQueryParams(['drive-tab' => 'partners'])
        ->test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertSee('Donors who intend to attend. Active accounts only.')
        ->assertSee('Facilities joining this drive.')
        ->assertSee('Awaiting a facility’s response.')
        ->assertDontSee('Turnout');

    expect($page->instance()->getTitle())->toBe('Ormoc City Hall');
    expect($page->instance()->getSubheading())
        ->toBe('Host Bank · Friday, November 20, 2026 at 8:00 AM');

    $infolist = $page->instance()->getSchema('infolist');
    $stats = collect($infolist->getFlatComponents())
        ->filter(fn ($component): bool => $component instanceof Stat)->values();

    expect($stats->map->getLabel()->all())->toBe(['Willing donors', 'Partner facilities', 'Pending invitations']);
    expect($stats->map->getValue()->all())->toBe([0, 0, 0]);
    expect($stats[0]->getUrl())->toBeNull();

    foreach ([1 => 'drive-partner-facilities', 2 => 'drive-invited-facilities'] as $index => $sectionId) {
        $url = $stats[$index]->getUrl();
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        expect($query['drive-tab'])->toBe('partners');
        expect(parse_url($url, PHP_URL_FRAGMENT))->toBe($sectionId);
        $page->assertSeeHtml('href="'.e($url).'"');
        expect(collect($infolist->getFlatComponents())->first(fn ($component): bool => $component->getId() === $sectionId))
            ->toBeInstanceOf(Section::class);
    }

    $tabs = collect($infolist->getComponents())->first(fn ($component): bool => $component instanceof Tabs);

    expect($tabs->getActiveTab())->toBe(2);
});

it('counts accepted and pending facilities separately and refreshes counts after cancelling an invitation', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);
    app(InviteBloodDrivePartnerAction::class)->handle($drive, $this->partner, $this->admin);
    app(RespondToBloodDriveInvitationAction::class)->accept($drive, $this->partnerAdmin);
    app(InviteBloodDrivePartnerAction::class)->handle($drive, $this->stranger, $this->admin);

    asFacility($this->admin, $this->bank);

    $page = Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()]);
    $stat = $page->instance()->getSchema('infolist')->getComponent('drive-stats.partner-facilities');
    expect($stat->getValue())->toBe(1);
    expect($page->instance()->getSchema('infolist')->getComponent('drive-stats.pending-invitations')->getValue())->toBe(1);

    app(CancelBloodDriveInvitationAction::class)->handle($drive, $this->stranger, $this->admin);
    $page->call('$refresh');

    expect($page->instance()->getSchema('infolist')->getComponent('drive-stats.pending-invitations')->getValue())->toBe(0);
    expect($page->instance()->getSchema('infolist')->getComponent('drive-stats.partner-facilities')->getValue())->toBe(1);
});

it('shows the host administrator the management actions', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);

    asFacility($this->admin, $this->bank);

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertOk()
        ->assertActionVisible(TestAction::make('cancel'))
        ->assertActionVisible(TestAction::make('postpone'))
        ->assertActionVisible(TestAction::make('venue'));
});

it('lets facility staff share the public drive by link or Facebook', function (): void {
    config(['app.url' => 'https://public.example.test']);
    $drive = surfaceDrive($this->bank, $this->admin);
    $publicUrl = "https://public.example.test/blood-drives/{$drive->id}";

    asFacility($this->clerk, $this->bank);

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->mountAction('shareDrive')
        ->assertSchemaStateSet(['publicUrl' => $publicUrl, 'driveReference' => (string) $drive->id])
        ->assertMountedActionModalSee(['Share this drive', 'Public drive link', 'Drive reference', 'Copy link', 'Copy reference', 'Share to Facebook', 'Close'])
        ->assertActionHasUrl('shareDriveOnFacebook', 'https://www.facebook.com/sharer/sharer.php?u='.rawurlencode($publicUrl))
        ->assertActionShouldOpenUrlInNewTab('shareDriveOnFacebook');
});

it('offers no management action to plain staff at the host', function (): void {
    // R5.3-EX2: every mutating action needs an ADMINISTRATOR.
    //
    // Asserted against the rendered buttons rather than with
    // `assertActionHidden`, because these actions are never *built* for a
    // non-administrator and Filament v5 cannot resolve an action that is not in
    // the tree at all. The rendered output is what proves the button is absent,
    // and it still fails if a merely-permissive policy let one through.
    $drive = surfaceDrive($this->bank, $this->admin);

    asFacility($this->clerk, $this->bank);

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertOk()
        ->assertDontSee('Cancel this drive')
        ->assertDontSee('Postpone or reschedule')
        ->assertDontSee('Invite a partner facility');
});

it('offers the partner only the three answers to its own invitation', function (): void {
    // R5.3-EX3, from both sides: a partner sees its own buttons and none of the
    // host's management of the drive. The host's actions are absent from the tree
    // rather than merely disabled, so this checks the rendered output - see the
    // plain-staff case above for why.
    $drive = surfaceDrive($this->bank, $this->admin);
    app(InviteBloodDrivePartnerAction::class)->handle($drive, $this->partner, $this->admin);

    asFacility($this->partnerAdmin, $this->partner);

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertActionVisible(TestAction::make('acceptPartnership'))
        ->assertActionVisible(TestAction::make('declinePartnership'))
        ->assertDontSee('Cancel this drive')
        ->assertDontSee('Postpone or reschedule')
        ->assertDontSee('Invite a partner facility');
});

it('accepts a partnership from the partner screen', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);
    app(InviteBloodDrivePartnerAction::class)->handle($drive, $this->partner, $this->admin);

    asFacility($this->partnerAdmin, $this->partner);

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->callAction(TestAction::make('acceptPartnership'))
        ->assertNotified();

    expect($drive->fresh()->hasAcceptedPartner($this->partner))->toBeTrue();
});

it('offers revert instead of cancel on a cancelled drive', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);
    app(CancelBloodDriveAction::class)->cancel($drive, $this->admin);

    asFacility($this->admin, $this->bank);

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertActionVisible(TestAction::make('revertCancellation'))
        ->assertDontSee('Cancel this drive');
});

it('offers neither cancel nor revert once the drive has finished', function (): void {
    // R5.3-EX9 and EX10 both stop at the end of the drive. It is created while its start is
    // still ahead (a drive cannot be created in the past), then time moves past its end.
    $this->travelTo(Carbon::create(2026, 9, 30, 9, 0, 0));
    $drive = surfaceDrive($this->bank, $this->admin, ['start' => Carbon::create(2026, 10, 1, 8, 0, 0)]);

    $this->travelTo(Carbon::create(2026, 10, 3, 9, 0, 0));

    asFacility($this->admin, $this->bank);

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertDontSee('Cancel this drive')
        ->assertDontSee('Revert the cancellation');
});

it('disables a schedule or venue change once something links to the drive', function (): void {
    // R5.3-EX12's freeze. Disabled rather than hidden, so the reason is visible
    // instead of the control simply vanishing.
    $drive = surfaceDrive($this->bank, $this->admin);

    DonationAttempt::query()->create([
        'donor_id' => T::donor(T::profile())->getKey(),
        'blood_bank_id' => $this->bank->getKey(),
        'from_blood_drive_id' => $drive->getKey(),
        'status' => 'WAITING_INTERVIEW',
        'started_at' => now(),
        'created_by' => $this->admin->getKey(),
        'updated_by' => $this->admin->getKey(),
        'version' => 1,
    ]);

    asFacility($this->admin, $this->bank);

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertActionDisabled(TestAction::make('postpone'))
        ->assertActionDisabled(TestAction::make('venue'))
        // The looser freeze: a link does not stop the partner list changing
        // (R5.3-EX13).
        ->assertActionEnabled(TestAction::make('organizationPartners'));
});

it('shows the host every timeline row and a partner only its own', function (): void {
    // R5.3-TAC10 at the rendered level, which is where a leak would actually be
    // visible to somebody.
    $drive = surfaceDrive($this->bank, $this->admin);
    app(InviteBloodDrivePartnerAction::class)->handle($drive, $this->partner, $this->admin);
    app(RespondToBloodDriveInvitationAction::class)->accept($drive, $this->partnerAdmin);
    app(UpdateBloodDriveAction::class)->handle(
        $drive,
        ['organization_partners' => ['City Sports Office']],
        $this->admin,
    );

    // The timeline is asserted on the relation manager rather than the parent
    // page: a relation manager renders as its own Livewire island, so its rows
    // never reach the page's HTML even though `assertSeeLivewire` confirms it is
    // present on it.
    //
    // Two things follow from that and both are load-bearing here. The manager is
    // mounted on its own, so the panel's auth guard has to be set up first or the
    // visibility scope resolves no staff account and fails closed to an empty
    // table. And the count comes from the rendered output rather than through
    // `assertCountTableRecords()`, which reads `getFilteredTableQuery()` — that
    // does not apply the relation's `modifyQueryUsing` scoping and would answer
    // for an unscoped table.
    asFacility($this->admin, $this->bank);

    $hostManager = Livewire::test(
        DriveTimelineRelationManager::class,
        ['ownerRecord' => $drive, 'pageClass' => ViewBloodDrive::class],
    )->call('loadTable');

    $hostManager->assertOk()
        ->assertSee('Drive created.')
        ->assertSee('Partner facility invited.')
        ->assertSee('Invitation accepted.')
        ->assertSee('Organization partners updated.');

    // And the page itself renders the manager, so the history is reachable from
    // the drive rather than only by mounting the component directly.
    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertOk()
        ->assertSeeLivewire(DriveTimelineRelationManager::class);

    // The scope reads the viewer at query time rather than caching one, so the
    // partner's session is established before its own render.
    asFacility($this->partnerAdmin, $this->partner);

    Livewire::test(
        DriveTimelineRelationManager::class,
        ['ownerRecord' => $drive, 'pageClass' => ViewBloodDrive::class],
    )
        ->call('loadTable')
        ->assertOk()
        ->assertSee('Invitation accepted.')
        // The invite names this partner, but the host recorded it, so it is the
        // host's row - R5.3-TAC9 against TAC10.
        ->assertDontSee('Drive created.')
        ->assertDontSee('Partner facility invited.')
        ->assertDontSee('Organization partners updated.');
});

it('serves the drive pages over real HTTP requests', function (): void {
    // The regression this pins: a Livewire component test builds its own panel
    // context, so it never reached Filament's tenancy scoping and passed while
    // the actual route threw. Only a real request through the panel exercises
    // `BelongsToTenant`, which is where a drive resource that is neither
    // named `bsfVerified` nor explicitly unscoped fails.
    //
    // Both panel gates are set open and the device is trusted, so the request
    // reaches the resource instead of stopping at the Terms or device-trust gate.
    $user = $this->admin->user;
    $user->update([
        'termsconditions_consented' => true,
        'require_pw_change' => false,
    ]);

    UserTrustedDevice::create([
        'user_id' => $user->id,
        'device_id' => $deviceId = (string) Str::uuid(),
        'platform' => 'WEB',
        'label' => 'Chrome on Windows',
        'trusted_at' => now(),
        'last_logged_in_at' => now(),
    ]);

    $drive = surfaceDrive($this->bank, $this->admin);

    Auth::guard('facility')->login($user);

    $this->withCookie('device_id', $deviceId)
        ->get("/facility/{$this->bank->slug}/blood-drives")
        ->assertOk();

    $this->withCookie('device_id', $deviceId)
        ->get("/facility/{$this->bank->slug}/blood-drives/{$drive->getKey()}")
        ->assertOk();
});

it('shows the willing headcount as a count and never as identities', function (): void {
    // R5.3-EX17 and TAC15: the aggregate is the whole of what staff see, so
    // there is no column here that could name a donor. The state is the bare
    // number - `->suffix()` is display-only, so it is not part of the value.
    $drive = surfaceDrive($this->bank, $this->admin);
    $activeAccounts = collect(['Active One', 'Active Two'])
        ->map(fn (string $name): DonorAccount => DonorAccount::factory()->create([
            'user_id' => T::user(T::profile($name))->getKey(),
            'active_status' => DonorAccountStatus::Active->value,
        ]));
    $deactivatedAccount = DonorAccount::factory()->create([
        'user_id' => T::user(T::profile('Deactivated'))->getKey(),
        'active_status' => DonorAccountStatus::Deactivated->value,
    ]);

    foreach ($activeAccounts->push($deactivatedAccount) as $account) {
        BloodDriveWillingDonor::factory()->create([
            'blood_drive_id' => $drive->getKey(),
            'donor_acc_id' => $account->getKey(),
        ]);
    }

    asFacility($this->admin, $this->bank);

    Livewire::test(ListBloodDrives::class)
        ->assertCanSeeTableRecords([$drive])
        ->assertTableColumnStateSet('willing_donors_with_active_accounts_count', 2, $drive);

    $page = Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()]);

    expect($page->instance()->getSchema('infolist')->getComponent('drive-stats.willing-donors')->getValue())->toBe(2);

    foreach ($activeAccounts as $account) {
        $page->assertDontSee($account->user->profile->last_name);
    }
});

/*
| R5.3 (drafted, not yet confirmed) - the schedule rules as the form shows them, and a started
| drive offering nothing but cancel.
*/

function scheduleFormData(array $overrides = []): array
{
    return [
        'start' => '2026-11-20 08:00',
        'end' => '2026-11-20 18:00',
        'venue_name' => 'Ormoc City Hall',
        'venue_latitude' => 11.0059,
        'venue_longitude' => 124.6075,
        'complete_address' => 'Rizal St, Ormoc City, Leyte',
        ...$overrides,
    ];
}

it('shows the schedule rules on the create form before anything is submitted (R5.3)', function (): void {
    asFacility($this->admin, $this->bank);

    Livewire::test(CreateBloodDrive::class)
        ->fillForm(scheduleFormData(['start' => '2026-10-03 08:00', 'end' => '2026-10-03 18:00']))
        ->call('create')
        ->assertHasFormErrors(['start'])
        ->fillForm(scheduleFormData(['end' => '2026-11-20 08:30']))
        ->call('create')
        ->assertHasFormErrors(['end'])
        ->fillForm(scheduleFormData(['end' => '2026-11-21 08:01']))
        ->call('create')
        ->assertHasFormErrors(['end']);

    expect(BloodDrive::query()->count())->toBe(0);
});

it('offers a started drive no action at all, and says why (R5.3)', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);

    $this->travelTo($drive->start->copy()->addMinutes(5));

    asFacility($this->admin, $this->bank);

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertActionHidden(TestAction::make('cancel'))
        ->assertActionDoesNotExist(TestAction::make('postpone'))
        ->assertActionDoesNotExist(TestAction::make('venue'))
        ->assertActionDoesNotExist(TestAction::make('organizationPartners'))
        ->assertActionDoesNotExist(TestAction::make('invitePartner'))
        ->assertSee('nothing about it can be changed any more');
});
it('offers a partner nothing to answer once the drive has started (R5.3)', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);

    app(InviteBloodDrivePartnerAction::class)->handle($drive, $this->partner, $this->admin);

    asFacility($this->partnerAdmin, $this->partner);

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertActionVisible(TestAction::make('acceptPartnership'));

    $this->travelTo($drive->start->copy()->addMinutes(5));

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertActionDoesNotExist(TestAction::make('acceptPartnership'))
        ->assertActionDoesNotExist(TestAction::make('declinePartnership'));
});

it('opens a new drive on the next hour, ending one hour later, with no notes under the pickers (R5.3)', function (): void {
    // "Now" in this file is 09:00:00; the next full hour is 10:00 (09:30 gives the same), and the
    // window ends 11:00, the minimum length.
    asFacility($this->admin, $this->bank);

    Livewire::test(CreateBloodDrive::class)
        ->assertFormSet([
            'start' => '2026-10-03 10:00',
            'end' => '2026-10-03 11:00',
        ])
        ->assertDontSee('announced ahead of time')
        ->assertDontSee('At least 1 hour and at most 24 hours');

    $this->travelTo(Carbon::create(2026, 10, 3, 9, 30, 0));

    Livewire::test(CreateBloodDrive::class)
        ->assertFormSet([
            'start' => '2026-10-03 10:00',
            'end' => '2026-10-03 11:00',
        ]);
});

it('keeps a new drive from starting sooner than the next hour on the form, while the action stays "not in the past" (R5.3)', function (): void {
    asFacility($this->admin, $this->bank);

    // 09:30 is later today but before the next full hour: the form refuses it...
    Livewire::test(CreateBloodDrive::class)
        ->fillForm(scheduleFormData(['start' => '2026-10-03 09:30', 'end' => '2026-10-03 11:30']))
        ->call('create')
        ->assertHasFormErrors(['start']);

    // ...and the next hour itself is accepted.
    Livewire::test(CreateBloodDrive::class)
        ->fillForm(scheduleFormData(['start' => '2026-10-03 10:00', 'end' => '2026-10-03 11:00']))
        ->call('create')
        ->assertHasNoFormErrors();

    // The action's own rule is unchanged: a start 30 minutes ahead is not in the past.
    $drive = app(CreateBloodDriveAction::class)->handle($this->bank, [
        ...scheduleFormData(),
        'start' => Carbon::create(2026, 10, 3, 9, 30, 0),
        'end' => Carbon::create(2026, 10, 3, 11, 30, 0),
    ], $this->admin);

    expect($drive->exists)->toBeTrue();
});

it('names the half-hour choice when a minute other than :00 or :30 is typed (R5.3)', function (): void {
    asFacility($this->admin, $this->bank);

    Livewire::test(CreateBloodDrive::class)
        ->fillForm(scheduleFormData(['start' => '2026-11-20 08:15', 'end' => '2026-11-20 18:00']))
        ->call('create')
        ->assertHasFormErrors(['start'])
        ->fillForm(scheduleFormData(['start' => '2026-11-20 08:30', 'end' => '2026-11-20 18:00']))
        ->call('create')
        ->assertHasNoFormErrors();
});

/*
| R5.3 - what the drive page shows: times a person can read, the participating facilities and the
| invited ones each in their own section, and nothing that belongs to the database.
*/

it('lists participating and invited facilities in their own sections (R5.3)', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);
    $waiting = T::facility('Waiting Bank');
    T::staff(T::user(T::profile('Waiting', 'Admin')), $waiting, BsfStaffRole::Administrator->value);

    app(InviteBloodDrivePartnerAction::class)->handle($drive, $this->partner, $this->admin);
    app(RespondToBloodDriveInvitationAction::class)->accept($drive->fresh(), $this->partnerAdmin);
    app(InviteBloodDrivePartnerAction::class)->handle($drive->fresh(), $waiting, $this->admin);

    asFacility($this->admin, $this->bank);

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertSee('Partner facilities')
        ->assertSee('Invited facilities')
        ->assertSeeInOrder(['Partner facilities', 'Partner Bank', 'Invited facilities', 'Waiting Bank']);
});

it('shows an accepted or an invited partner the same sections as the host (R5.3)', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);
    $other = T::facility('Other Partner Bank');
    T::staff(T::user(T::profile('Other', 'Admin')), $other, BsfStaffRole::Administrator->value);

    app(InviteBloodDrivePartnerAction::class)->handle($drive, $this->partner, $this->admin);
    app(RespondToBloodDriveInvitationAction::class)->accept($drive->fresh(), $this->partnerAdmin);
    app(InviteBloodDrivePartnerAction::class)->handle($drive->fresh(), $other, $this->admin);

    // the accepted partner
    asFacility($this->partnerAdmin, $this->partner);

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertSeeInOrder(['Partner facilities', 'Partner Bank', 'Invited facilities', 'Other Partner Bank']);

    // the invited one
    $otherAdmin = $other->staffAccounts()->first();
    asFacility($otherAdmin, $other);

    Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertSeeInOrder(['Partner facilities', 'Partner Bank', 'Invited facilities', 'Other Partner Bank']);
});

it('warns, not merely notes, that postponing or changing the venue clears the willing donors (R5.3)', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);

    asFacility($this->admin, $this->bank);

    foreach (['postpone', 'venue'] as $name) {
        $page = Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
            ->mountAction(TestAction::make($name));

        // the schema is built by the mounted action itself; getMountedActionSchema() is protected
        $schema = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName());
        $first = $schema->getComponents()[0];

        expect($first)->toBeInstanceOf(Callout::class)
            ->and($first->getHeading())->toBe('Willing donors will be cleared')
            ->and($first->getStatus())->toBe('warning');
    }
});

it('puts a Cancel beside each waiting invitation, for the host administrator, and not beside an accepted partner (R5.3)', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);
    $waiting = T::facility('Waiting Bank');
    T::staff(T::user(T::profile('Waiting', 'Admin')), $waiting, BsfStaffRole::Administrator->value);

    app(InviteBloodDrivePartnerAction::class)->handle($drive, $this->partner, $this->admin);
    app(RespondToBloodDriveInvitationAction::class)->accept($drive->fresh(), $this->partnerAdmin);
    app(InviteBloodDrivePartnerAction::class)->handle($drive->fresh(), $waiting, $this->admin);

    asFacility($this->admin, $this->bank);

    $page = Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertSee('Waiting Bank, invited')
        ->callAction(TestAction::make('cancelInvitation'.$waiting->getKey())->schemaComponent('invited'.$waiting->getKey()))
        ->assertNotified('Invitation cancelled');

    expect($drive->partners()->pluck('partner_bsf_id')->all())->toBe([$this->partner->getKey()]);

    $page->assertSee('No invitation is waiting for an answer.');
});

it('shows a partner the waiting invitations without a Cancel (R5.3)', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);
    $other = T::facility('Other Partner Bank');
    T::staff(T::user(T::profile('Other', 'Admin')), $other, BsfStaffRole::Administrator->value);

    app(InviteBloodDrivePartnerAction::class)->handle($drive, $this->partner, $this->admin);
    app(InviteBloodDrivePartnerAction::class)->handle($drive->fresh(), $other, $this->admin);

    asFacility($this->partnerAdmin, $this->partner);

    // The row is listed, but its Cancel is not offered to a partner: the action cannot even be
    // resolved for it.
    $page = Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()])
        ->assertSee('Other Partner Bank, invited');

    expect(fn () => $page->callAction(TestAction::make('cancelInvitation'.$other->getKey())->schemaComponent('invited'.$other->getKey())))
        ->toThrow(ActionNotResolvableException::class);
});

it('offers the revert instead of the cancel once the drive is cancelled, and back again (R5.3)', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);

    asFacility($this->admin, $this->bank);

    $page = Livewire::test(ViewBloodDrive::class, ['record' => $drive->getKey()]);
    $offered = fn (): array => collect($page->instance()->getCachedHeaderActions())
        ->filter(fn ($action): bool => method_exists($action, 'getName'))
        ->map(fn ($action): string => $action->getName())
        ->values()->all();

    expect($offered())->toContain('cancel')->not->toContain('revertCancellation');

    // The drive history is its own component: it is told to read again, so the new entry shows without a reload.
    $page->callAction(TestAction::make('cancel'))->assertDispatched('timeline-changed');

    expect($offered())->toContain('revertCancellation')->not->toContain('cancel');

    $page->callAction(TestAction::make('revertCancellation'));

    expect($offered())->toContain('cancel')->not->toContain('revertCancellation');
});

/*
| R5.3 (drafted, not yet confirmed) - the drive list in tabs. A drive is on exactly one of Upcoming, Ongoing, Finished
| and Cancelled; Invitations holds the ones this facility was invited to and has not answered.
*/

/** The drives on a tab of the list, by id. */
function drivesInTab(string $tab): array
{
    return Livewire::test(ListBloodDrives::class)
        ->set('activeTab', $tab)
        ->instance()
        ->getTableRecords()
        ->pluck('id')
        ->all();
}

it('files each drive under one of Upcoming, Ongoing, Finished and Cancelled, and every one under All (R5.3)', function (): void {
    $now = Carbon::now()->startOfMinute();

    $finished = surfaceDrive($this->bank, $this->admin, ['start' => $now->copy()->addDay()])->getKey();
    $ongoing = surfaceDrive($this->bank, $this->admin, ['start' => $now->copy()->addDays(2)])->getKey();
    $upcoming = surfaceDrive($this->bank, $this->admin, ['start' => $now->copy()->addDays(10)])->getKey();
    $cancelledDrive = surfaceDrive($this->bank, $this->admin, ['start' => $now->copy()->addDays(12)]);
    app(CancelBloodDriveAction::class)->cancel($cancelledDrive, $this->admin);
    $cancelled = $cancelledDrive->getKey();

    // Two days on: the first drive has ended, the second is under way.
    $this->travelTo($now->copy()->addDays(2)->addHour());

    asFacility($this->admin, $this->bank);

    expect(drivesInTab('upcoming'))->toBe([$upcoming])
        ->and(drivesInTab('ongoing'))->toBe([$ongoing])
        ->and(drivesInTab('finished'))->toBe([$finished])
        ->and(drivesInTab('cancelled'))->toBe([$cancelled])
        ->and(drivesInTab('all'))->toEqualCanonicalizing([$finished, $ongoing, $upcoming, $cancelled]);
});

it('lists the drives this facility was invited to and has not answered under Invitations, until it answers (R5.3)', function (): void {
    $invited = surfaceDrive($this->bank, $this->admin);
    $answered = surfaceDrive($this->bank, $this->admin, ['start' => Carbon::create(2026, 11, 25, 8, 0, 0)]);
    $notInvited = surfaceDrive($this->bank, $this->admin, ['start' => Carbon::create(2026, 11, 28, 8, 0, 0)]);

    app(InviteBloodDrivePartnerAction::class)->handle($invited, $this->partner, $this->admin);
    app(InviteBloodDrivePartnerAction::class)->handle($answered, $this->partner, $this->admin);
    app(RespondToBloodDriveInvitationAction::class)->accept($answered->fresh(), $this->partnerAdmin);

    asFacility($this->partnerAdmin, $this->partner);

    // Both invited drives are Upcoming for the partner; only the unanswered one is an invitation.
    expect(drivesInTab('invitations'))->toBe([$invited->getKey()])
        ->and(drivesInTab('upcoming'))->toEqualCanonicalizing([$invited->getKey(), $answered->getKey()])
        ->and(drivesInTab('all'))->not->toContain($notInvited->getKey());

    // The host has invited, not been invited.
    asFacility($this->admin, $this->bank);

    expect(drivesInTab('invitations'))->toBe([]);
});

it('opens the drive list on Upcoming, soonest first, and the others newest first (R5.3)', function (): void {
    $soon = surfaceDrive($this->bank, $this->admin, ['start' => Carbon::create(2026, 11, 20, 8, 0, 0)])->getKey();
    $later = surfaceDrive($this->bank, $this->admin, ['start' => Carbon::create(2026, 12, 5, 8, 0, 0)])->getKey();

    asFacility($this->admin, $this->bank);

    Livewire::test(ListBloodDrives::class)->assertSet('activeTab', 'upcoming');

    expect(drivesInTab('upcoming'))->toBe([$soon, $later])
        ->and(drivesInTab('all'))->toBe([$later, $soon]);
});

it('reads a cancelled drive as Cancelled in the one Phase column, under its phase (R5.3)', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);
    $plain = surfaceDrive($this->bank, $this->admin, ['start' => Carbon::create(2026, 12, 5, 8, 0, 0)]);
    app(CancelBloodDriveAction::class)->cancel($drive, $this->admin);

    asFacility($this->admin, $this->bank);

    Livewire::test(ListBloodDrives::class)
        ->set('activeTab', 'all')
        ->assertTableColumnStateSet('phase', 'Cancelled', $drive)
        ->assertTableColumnStateSet('phase', 'Upcoming', $plain)
        ->assertTableColumnDoesNotExist('cancelled_at');
});

it('marks a drive the facility was invited to and has not answered as Invited in the partner column (R5.3)', function (): void {
    $drive = surfaceDrive($this->bank, $this->admin);
    app(InviteBloodDrivePartnerAction::class)->handle($drive, $this->partner, $this->admin);

    asFacility($this->partnerAdmin, $this->partner);

    Livewire::test(ListBloodDrives::class)
        ->assertTableColumnStateSet('partners_count', ['1', 'Invited'], $drive);

    app(RespondToBloodDriveInvitationAction::class)->accept($drive->fresh(), $this->partnerAdmin);

    // Answered, and for the host who did the inviting, it is only the count.
    Livewire::test(ListBloodDrives::class)
        ->assertTableColumnStateSet('partners_count', ['1'], $drive);

    asFacility($this->admin, $this->bank);

    Livewire::test(ListBloodDrives::class)
        ->assertTableColumnStateSet('partners_count', ['1'], $drive);
});

it('shows the year of a drive\'s start only when it is not this year (R5.3)', function (): void {
    // Fixed, so the test does not depend on how near the end of the year it is run.
    $this->travelTo(Carbon::create(2026, 6, 1, 9, 0, 0));

    $thisYear = surfaceDrive($this->bank, $this->admin, ['start' => Carbon::now()->addDays(3)->setTime(8, 0)]);
    $nextYear = surfaceDrive($this->bank, $this->admin, ['start' => Carbon::now()->addYear()->setTime(8, 0)]);

    asFacility($this->admin, $this->bank);

    Livewire::test(ListBloodDrives::class)
        ->set('activeTab', 'all')
        ->assertTableColumnFormattedStateSet('start', $thisYear->start->format('M j, g:i A'), $thisYear)
        ->assertTableColumnFormattedStateSet('start', $nextYear->start->format('M j, Y, g:i A'), $nextYear);
});
