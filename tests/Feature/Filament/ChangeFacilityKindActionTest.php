<?php

use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\ViewBsfVerified;
use App\Jobs\DeliverNotificationContact;
use App\Models\BsfVerified;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/*
| R3.1: the app admin changes a facility's kind from the facility's page, confirming with its name. The rules themselves
| are in ChangeFacilityKindTest; this checks the page is wired to them, for an active and a suspended facility.
*/

beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    $this->actingAs(User::factory()->withAppAdmin()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('changes the kind from the facility\'s page once its name is typed, whether it is active or suspended (R3.1)', function (BsfStatus $status): void {
    $facility = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => $status->value, 'display_name' => 'List Bank'])->fresh();

    Livewire::test(ViewBsfVerified::class, ['record' => $facility->getRouteKey()])
        ->callAction('changeKind', ['facility_name' => 'Somewhere Else'])
        ->assertHasActionErrors(['facility_name']);

    expect($facility->fresh()->kind)->toBe(BsfKind::BloodBank);

    Livewire::test(ViewBsfVerified::class, ['record' => $facility->getRouteKey()])
        ->callAction('changeKind', ['facility_name' => 'List Bank'])
        ->assertHasNoActionErrors();

    expect($facility->fresh())
        ->kind->toBe(BsfKind::BloodStation)
        ->status->toBe($status);
})->with([
    'active' => [BsfStatus::Active],
    'suspended' => [BsfStatus::Suspended],
]);
