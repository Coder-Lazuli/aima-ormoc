<?php

use App\Filament\Facility\Pages\Auth\Login;
use App\Filament\Facility\Pages\RegisterAccount;
use App\Filament\Facility\Resources\Accounts\FacilityAccountResource;
use App\Filament\Facility\Resources\Audits\FacilityAuditResource;
use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\DomainLogs\DomainLogResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Filament\Facility\Resources\Donors\DonorResource;
use App\Filament\Facility\Resources\ScarcityThresholds\BsfScarcityThresholdResource;
use App\Filament\Facility\Resources\Unverified\FacilityUnverifiedResource;
use App\Models\BsfVerified;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Vite;

it('wires the facility panel to the bsf-staff guard and the BsfVerified tenant', function (): void {
    $panel = Filament::getPanel('facility');

    expect($panel->getId())->toBe('facility')
        ->and($panel->getViteTheme())->toBe('resources/css/filament/facility/theme.css')
        ->and($panel->getPath())->toBe('facility')
        ->and($panel->getAuthGuard())->toBe('facility')
        ->and($panel->hasTenancy())->toBeTrue()
        ->and($panel->getTenantModel())->toBe(BsfVerified::class)
        ->and($panel->getTenantOwnershipRelationshipName())->toBe('bsfVerified')
        ->and($panel->getLoginRouteAction())->toBe(Login::class);
});

it('does not expose tenant registration on the facility panel', function (): void {
    $panel = Filament::getPanel('facility');

    expect($panel->hasTenantRegistration())->toBeFalse();
});

it('leaves fragment links to the browser instead of SPA navigation', function (): void {
    // A "#stage-interview" link must scroll and open its tab in place; SPA navigation would re-render the page instead.
    expect(Filament::getPanel('facility')->getSpaUrlExceptions())->toContain('#*');
});

it('serves the facility login page at /facility/login', function (): void {
    $this->get('/facility/login')
        ->assertOk()
        ->assertSee(Vite::asset('resources/css/filament/facility/theme.css'), escape: false)
        ->assertDontSee('list-tabs.css', escape: false);
});

it('redirects guests away from tenant routes to the facility login', function (): void {
    $this->get('/facility')->assertRedirect(route('filament.facility.auth.login'));
});

it('keeps facility administration links out of the sidebar', function (): void {
    expect(FacilityUnverifiedResource::shouldRegisterNavigation())->toBeFalse()
        ->and(FacilityUnverifiedResource::getNavigationLabel())->toBe('Unverified facilities');
});

it('groups the remaining facility navigation by operational relationship', function (): void {
    expect(FacilityAccountResource::getNavigationGroup())->toBe('Users')
        // Register account is reached from the Accounts list, not the sidebar.
        ->and(RegisterAccount::shouldRegisterNavigation())->toBeFalse()
        ->and(DonorResource::getNavigationGroup())->toBe('Donors')
        ->and(DonationAttemptResource::getNavigationGroup())->toBe('Donors')
        ->and(FacilityAuditResource::getNavigationGroup())->toBe('Audit & Compliance');
});

it('lays the facility sidebar out as Blood Units, Blood Requests, Blood drives, Donors, Users, Other People, Audit (R1.18)', function (): void {
    expect(BloodUnitResource::getNavigationGroup())->toBe('Blood Units')
        ->and(BloodUnitResource::getNavigationLabel())->toBe('Our Units')
        ->and(BloodRequestResource::getNavigationGroup())->toBe('Blood Requests')
        ->and(DonationAttemptResource::getNavigationGroup())->toBe('Donors')
        ->and(DonorResource::getNavigationGroup())->toBe('Donors')
        ->and(BloodDriveResource::getNavigationGroup())->toBe('Blood drives');

    // The panel lists the groups in the order the sidebar reads.
    $groups = collect(Filament::getPanel('facility')->getNavigationGroups())
        ->map(fn ($group): string => $group->getLabel())
        ->all();

    expect($groups)->toBe(['Blood Units', 'Blood Requests', 'Blood drives', 'Donors', 'Users', 'Other People', 'Audit & Compliance']);
});

it('orders the facility sidebar so no two items in a group share a sort', function (): void {
    // RegisterAccount is left out: it is reached from the Persons list and has no sidebar item.
    $sorts = collect([
        DonorResource::class,
        DonationAttemptResource::class,
        BloodDriveResource::class,
        BloodRequestResource::class,
        BloodUnitResource::class,
        FacilityAuditResource::class,
        DomainLogResource::class,
    ])->groupBy(fn (string $class): ?string => $class::getNavigationGroup())
        ->map(fn (Collection $group): array => $group->map(fn (string $class): ?int => $class::getNavigationSort())->filter(fn (?int $sort): bool => $sort !== null)->all());

    $collisions = $sorts
        ->map(fn (array $groupSorts): array => array_keys(array_filter(array_count_values($groupSorts), fn (int $n): bool => $n > 1)))
        ->filter(fn (array $duplicated): bool => $duplicated !== []);

    expect($collisions->toArray())->toBe([]);
});

it('keeps scarcity thresholds out of the sidebar (R5.4)', function (): void {
    expect(BsfScarcityThresholdResource::shouldRegisterNavigation())->toBeFalse();
});
