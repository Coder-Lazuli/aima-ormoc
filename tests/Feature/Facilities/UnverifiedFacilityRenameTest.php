<?php

use App\Actions\CreateUnverifiedFacilityAction;
use App\Actions\RenameUnverifiedFacilityAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Exceptions\SimilarFacilityExists;
use App\Filament\Resources\BloodServiceFacilities\Unverified\Pages\EditUnverifiedFacility;
use App\Filament\Resources\BloodServiceFacilities\Unverified\Pages\ListUnverifiedFacilities;
use App\Filament\Resources\BloodServiceFacilities\Unverified\UnverifiedFacilityResource;
use App\Models\Audit;
use App\Models\BloodServiceFacility;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R3.2 — correcting an unverified facility's name: by the staff who registered
 * it while nobody else refers to it, and by an app administrator at any time.
 */

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
    T::seedReferenceData();

    // created_by / updated_by on a facility come from whoever is signed in.
    $this->actingAs(User::factory()->create(['status' => 'VERIFIED', 'verified_at' => now()]));

    $this->bankA = T::facility('Ormoc Blood Bank');
    $this->staffA = T::staff(T::user(T::profile('Ana', 'Staff')), $this->bankA, 'STAFF');

    $this->bankB = T::facility('Other Blood Bank');
    $this->staffB = T::staff(T::user(T::profile('Ben', 'Staff')), $this->bankB, 'STAFF');

    $this->admin = User::factory()->withAppAdmin()->create(['status' => 'VERIFIED', 'verified_at' => now()]);

    $this->placeholder = app(CreateUnverifiedFacilityAction::class)->handle('Kananga Helth Center', $this->staffA);
});

it('records which facility registered the placeholder (R3.2)', function (): void {
    expect($this->placeholder->created_by_bsf_verified_id)->toBe($this->bankA->getKey());
});

it('lets the registering facility staff fix a typo while nothing else refers to it (R3.2)', function (): void {
    $renamed = app(RenameUnverifiedFacilityAction::class)->asStaff($this->placeholder, 'Kananga Health Center', $this->staffA);

    expect($renamed->display_name)->toBe('Kananga Health Center')
        ->and(BloodServiceFacility::find($this->placeholder->bsf_id)->full_name)->toBe('Kananga Health Center')
        ->and(BloodServiceFacility::find($this->placeholder->bsf_id)->version)->toBe(2);
});

it('audits a rename with the old and new name and the actor role (R3.2)', function (): void {
    app(RenameUnverifiedFacilityAction::class)->asStaff($this->placeholder, 'Kananga Health Center', $this->staffA);

    $audit = Audit::query()->latest('id')->firstOrFail();

    expect($audit->action->code)->toBe('FACILITY_UPDATED')
        ->and($audit->details['changes']['display_name'])->toBe(['Kananga Helth Center', 'Kananga Health Center'])
        ->and($audit->details['verified'])->toBeFalse()
        ->and($audit->subject_id)->toBe($this->placeholder->bsf_id);
});

it('refuses staff of another facility (R3.2)', function (): void {
    expect(fn () => app(RenameUnverifiedFacilityAction::class)->asStaff($this->placeholder, 'Kananga Health Center', $this->staffB))
        ->toThrow(AuthorizationException::class);
});

it('is not blocked by the registering facility own records (R3.2)', function (): void {
    T::unit($this->bankA, $this->staffA, BloodUnitStatus::Stored, ['source_bsf_id' => $this->placeholder->bsf_id]);

    $renamed = app(RenameUnverifiedFacilityAction::class)->asStaff($this->placeholder, 'Kananga Health Center', $this->staffA);

    expect($renamed->display_name)->toBe('Kananga Health Center');
});

it('is closed to staff once another facility holds a unit that names it (R3.2)', function (): void {
    T::unit($this->bankB, $this->staffB, BloodUnitStatus::Stored, ['source_bsf_id' => $this->placeholder->bsf_id]);

    expect(fn () => app(RenameUnverifiedFacilityAction::class)->asStaff($this->placeholder, 'Kananga Health Center', $this->staffA))
        ->toThrow(AuthorizationException::class);

    // The app administrator still can.
    $renamed = app(RenameUnverifiedFacilityAction::class)->asAppAdministrator($this->placeholder, 'Kananga Health Center', $this->admin);

    expect($renamed->display_name)->toBe('Kananga Health Center');
});

it('is closed to staff once another facility appears in the history of a unit that names it (R3.2)', function (): void {
    $unit = T::unit($this->bankA, $this->staffA, BloodUnitStatus::Stored, ['source_bsf_id' => $this->placeholder->bsf_id]);

    DB::table('blood_unit_timeline')->insert([
        'blood_id' => $unit->serial_number,
        'action' => 'STORED',
        'recorded_by' => $this->staffB->getKey(),
        'bsf_verified_id_at_time' => $this->bankB->getKey(),
        'description' => 'Held briefly elsewhere.',
        'occured_at' => now(),
        'created_at' => now(),
    ]);

    expect(fn () => app(RenameUnverifiedFacilityAction::class)->asStaff($this->placeholder, 'Kananga Health Center', $this->staffA))
        ->toThrow(AuthorizationException::class);
});

it('has no time limit for the registering facility (R3.2)', function (): void {
    $this->travel(40)->days();

    $renamed = app(RenameUnverifiedFacilityAction::class)->asStaff($this->placeholder, 'Kananga Health Center', $this->staffA);

    expect($renamed->display_name)->toBe('Kananga Health Center');
});

it('leaves a placeholder with no recorded registering facility to the app administrator (R3.2)', function (): void {
    $this->placeholder->forceFill(['created_by_bsf_verified_id' => null])->save();

    expect(fn () => app(RenameUnverifiedFacilityAction::class)->asStaff($this->placeholder->fresh(), 'Kananga Health Center', $this->staffA))
        ->toThrow(AuthorizationException::class);
});

it('refuses staff of a suspended facility (R3.2)', function (): void {
    $this->bankA->update(['status' => BsfStatus::Suspended]);

    expect(fn () => app(RenameUnverifiedFacilityAction::class)->asStaff($this->placeholder, 'Kananga Health Center', $this->staffA->fresh()))
        ->toThrow(AuthorizationException::class);
});

it('refuses a name another facility already has however it is typed (R3.2)', function (): void {
    BsfVerified::factory()->create(['display_name' => 'Gatchalian Medical Center']);

    expect(fn () => app(RenameUnverifiedFacilityAction::class)->asStaff($this->placeholder, 'gatchalian  medical CENTER', $this->staffA))
        ->toThrow(ValidationException::class);
});

it('holds a look-alike rename until confirmed (R3.2)', function (): void {
    BsfVerified::factory()->create(['display_name' => 'Gatchalian Medical Center']);
    $action = app(RenameUnverifiedFacilityAction::class);

    expect(fn () => $action->asStaff($this->placeholder, 'Gatchalian Medical Ctr', $this->staffA))
        ->toThrow(SimilarFacilityExists::class);

    expect($action->asStaff($this->placeholder, 'Gatchalian Medical Ctr', $this->staffA, confirmedDistinct: true)->display_name)
        ->toBe('Gatchalian Medical Ctr');
});

it('allows keeping the name or changing only its case (R3.2)', function (): void {
    $action = app(RenameUnverifiedFacilityAction::class);

    expect($action->asStaff($this->placeholder, 'Kananga Helth Center', $this->staffA)->display_name)->toBe('Kananga Helth Center')
        ->and($action->asStaff($this->placeholder, 'KANANGA Helth CENTER', $this->staffA)->display_name)->toBe('KANANGA Helth CENTER');
});

it('lets only an active app administrator use the administrator path (R3.2)', function (): void {
    $notAdmin = User::factory()->create(['status' => 'VERIFIED', 'verified_at' => now()]);

    expect(fn () => app(RenameUnverifiedFacilityAction::class)->asAppAdministrator($this->placeholder, 'Kananga Health Center', $notAdmin))
        ->toThrow(AuthorizationException::class);

    $this->admin->appAdminAccount->forceFill(['suspended' => true])->save();

    expect(fn () => app(RenameUnverifiedFacilityAction::class)->asAppAdministrator($this->placeholder, 'Kananga Health Center', $this->admin->fresh()))
        ->toThrow(AuthorizationException::class);
});

it('never deletes a placeholder from the administrator resource (R3.2)', function (): void {
    expect(UnverifiedFacilityResource::canCreate())->toBeFalse()
        ->and(UnverifiedFacilityResource::canDeleteAny())->toBeFalse();
});

it('lists and corrects a placeholder from the administrator panel (R3.2)', function (): void {
    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ListUnverifiedFacilities::class)
        ->assertCanSeeTableRecords([$this->placeholder]);

    Livewire::test(EditUnverifiedFacility::class, ['record' => $this->placeholder->getKey()])
        ->fillForm(['full_name' => 'Kananga Health Center'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(BsfUnverified::find($this->placeholder->getKey())->display_name)->toBe('Kananga Health Center');
});
