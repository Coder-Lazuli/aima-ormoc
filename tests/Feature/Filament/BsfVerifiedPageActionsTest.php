<?php

use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\ViewBsfVerified;
use App\Jobs\DecommissionFacilityJob;
use App\Jobs\DeliverNotificationContact;
use App\Models\BsfVerified;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/*
| R3.1: what an app admin does to a verified facility is on its page. The actions' own rules are in AuditFacilityTest and
| ChangeFacilityKindActionTest; this checks what the page offers for each status and where Decommission leaves the admin.
*/

beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class, DecommissionFacilityJob::class]);

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    $this->actingAs(User::factory()->withAppAdmin()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function pageFacility(BsfStatus $status = BsfStatus::Active): BsfVerified
{
    return BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => $status->value, 'display_name' => 'Page Bank'])->fresh();
}

it('offers Suspend to an active facility and Reactivate to a suspended one, never both (R3.1)', function (BsfStatus $status, string $offered, string $withheld): void {
    Livewire::test(ViewBsfVerified::class, ['record' => pageFacility($status)->getRouteKey()])
        ->assertActionVisible($offered)
        ->assertActionHidden($withheld);
})->with([
    'active' => [BsfStatus::Active, 'suspend', 'reactivate'],
    'suspended' => [BsfStatus::Suspended, 'reactivate', 'suspend'],
]);

it('goes back to the list once a facility is decommissioned, since its page has left it (R3.1)', function (): void {
    $facility = pageFacility();

    Livewire::test(ViewBsfVerified::class, ['record' => $facility->getRouteKey()])
        ->callAction('decommission', ['facility_name' => 'Page Bank'])
        ->assertHasNoActionErrors()
        ->assertRedirect(BsfVerifiedResource::getUrl('index'));

    expect($facility->fresh()->status)->toBe(BsfStatus::Decommissioned);
});

it('decommissions nothing when the typed name is wrong (R3.1)', function (): void {
    $facility = pageFacility();

    Livewire::test(ViewBsfVerified::class, ['record' => $facility->getRouteKey()])
        ->callAction('decommission', ['facility_name' => 'Somewhere Else'])
        ->assertHasActionErrors(['facility_name'])
        ->assertNoRedirect();

    expect($facility->fresh()->status)->toBe(BsfStatus::Active);
});
