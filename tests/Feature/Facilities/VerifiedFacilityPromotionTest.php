<?php

use App\Actions\CreateUnverifiedFacilityAction;
use App\Actions\CreateVerifiedFacilityAction;
use App\Actions\RenameUnverifiedFacilityAction;
use App\Enums\BloodUnitStatus;
use App\Exceptions\SimilarFacilityExists;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\CreateBsfVerified;
use App\Models\Audit;
use App\Models\BloodServiceFacility;
use App\Models\BsfScarcityThreshold;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Models\User;
use App\Services\Facilities\FacilityNameMatcher;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;
use Tests\Support\BsfVerifiedFixtures as F;

/*
 * R3.1 / R3.2 — verifying an unverified facility. A new verified facility is
 * created and the unverified one is frozen and linked to it. Nothing is
 * migrated: what was recorded about the unverified facility stays as it was.
 */

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
    T::seedReferenceData();

    $this->actingAs(User::factory()->create(['status' => 'VERIFIED', 'verified_at' => now()]));

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Ana', 'Staff')), $this->bank, 'STAFF');

    $this->admin = User::factory()->withAppAdmin()->create(['status' => 'VERIFIED', 'verified_at' => now()]);

    $this->placeholder = app(CreateUnverifiedFacilityAction::class)->handle('Kananga Health Center', $this->staff);
});

function facilityData(string $name): array
{
    return F::form(['full_name' => $name, 'display_name' => $name, 'logo_img' => 'bsf/logos/kananga.png']);
}

function verifyPlaceholder(object $test, string $name = 'Kananga Health Center'): BsfVerified
{
    return app(CreateVerifiedFacilityAction::class)->handle(facilityData($name), $test->admin, $test->placeholder);
}

it('creates a new verified facility and freezes the unverified one, linked to it (R3.2)', function (): void {
    $verified = verifyPlaceholder($this);
    $placeholder = $this->placeholder->fresh();

    expect($verified->bsf_id)->not->toBe($placeholder->bsf_id)
        ->and($placeholder->isPromoted())->toBeTrue()
        ->and($placeholder->promoted_to_bsf_verified_id)->toBe($verified->getKey())
        ->and($placeholder->promoted_by)->toBe($this->admin->getKey())
        ->and($placeholder->promoted_at)->not->toBeNull();
});

it('releases the name so the verified facility can take it, and keeps the old name for its records (R3.2)', function (): void {
    $verified = verifyPlaceholder($this);

    $frozen = BloodServiceFacility::find($this->placeholder->bsf_id);
    $new = BloodServiceFacility::find($verified->bsf_id);

    expect($frozen->display_name)->toBe('Kananga Health Center')
        ->and($new->display_name)->toBe('Kananga Health Center')
        ->and($frozen->name_key)->toBeNull()
        ->and($frozen->full_name_key)->toBeNull()
        ->and($new->name_key)->toBe('kananga health center');
});

it('migrates nothing: a unit that names the unverified facility keeps naming it (R3.2)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [
        'source_bsf_id' => $this->placeholder->bsf_id,
        'destination_bsf_id' => $this->placeholder->bsf_id,
    ]);

    $verified = verifyPlaceholder($this);

    expect($unit->fresh()->source_bsf_id)->toBe($this->placeholder->bsf_id)
        ->and($unit->fresh()->destination_bsf_id)->toBe($this->placeholder->bsf_id)
        ->and($unit->fresh()->destination_bsf_id)->not->toBe($verified->bsf_id);
});

it('leaves the frozen facility with no verified role, so old records keep their mode (R3.2)', function (): void {
    verifyPlaceholder($this);

    // Dispatch decides a unit leaves the system when its destination has no
    // verified role. The frozen facility still has none.
    expect(BsfVerified::query()->where('bsf_id', $this->placeholder->bsf_id)->exists())->toBeFalse();
});

it('provisions the scarcity thresholds and leaves the setup hold on (R3.1)', function (): void {
    $verified = verifyPlaceholder($this);

    expect(BsfScarcityThreshold::query()->where('bsf_verified_id', $verified->getKey())->count())->toBe(32)
        ->and($verified->fresh()->scarcity_configured)->toBeFalse();
});

it('stops listing the frozen facility and offers the verified one instead (R3.2)', function (): void {
    $verified = verifyPlaceholder($this);

    $matches = app(FacilityNameMatcher::class)->matches('Kananga Health Center')->where('name', 'Kananga Health Center');

    expect(BsfUnverified::query()->notPromoted()->whereKey($this->placeholder->getKey())->exists())->toBeFalse()
        ->and($matches)->toHaveCount(1)
        ->and($matches->first()['id'])->toBe($verified->bsf_id)
        ->and($matches->first()['verified'])->toBeTrue();
});

it('audits the new facility as promoted and the frozen one as verified-as (R3.2)', function (): void {
    $verified = verifyPlaceholder($this);

    $created = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'FACILITY_CREATED'))->latest('id')->firstOrFail();
    $frozen = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'FACILITY_UPDATED'))->latest('id')->firstOrFail();

    expect($created->subject_id)->toBe($verified->bsf_id)
        ->and($created->details)->toEqual([
            'verified' => true,
            'promoted_from_unverified' => true,
            'unverified_bsf_id' => $this->placeholder->bsf_id,
        ])
        ->and($frozen->subject_id)->toBe($this->placeholder->bsf_id)
        ->and($frozen->details)->toBe(['verified' => false, 'verified_as_bsf_id' => $verified->bsf_id]);
});

it('can take a different name than the unverified one (R3.2)', function (): void {
    $verified = verifyPlaceholder($this, 'Kananga Municipal Health Center');

    expect($verified->display_name)->toBe('Kananga Municipal Health Center')
        ->and(BloodServiceFacility::find($this->placeholder->bsf_id)->display_name)->toBe('Kananga Health Center');
});

it('refuses to create another facility with an unverified facility name and points at verifying it (R3.2)', function (): void {
    try {
        app(CreateVerifiedFacilityAction::class)->handle(facilityData('Kananga Health Center'), $this->admin);
        $this->fail('Expected a refusal.');
    } catch (ValidationException $exception) {
        expect(collect($exception->errors())->flatten()->first())->toContain('already registered as an unverified facility');
    }
});

it('holds a look-alike of an existing facility until confirmed (R3.2)', function (): void {
    $action = app(CreateVerifiedFacilityAction::class);

    expect(fn () => $action->handle(facilityData('Kananga Health Ctr'), $this->admin))
        ->toThrow(SimilarFacilityExists::class);

    expect($action->handle(facilityData('Kananga Health Ctr'), $this->admin, confirmedDistinct: true)->display_name)
        ->toBe('Kananga Health Ctr');
});

it('creates an ordinary new facility when nothing is similar (R3.1)', function (): void {
    $verified = app(CreateVerifiedFacilityAction::class)->handle(facilityData('Albuera Medical Center'), $this->admin);

    expect($verified->display_name)->toBe('Albuera Medical Center')
        ->and(Audit::query()->latest('id')->firstOrFail()->details)->toBe(['verified' => true]);
});

it('refuses to verify the same unverified facility twice (R3.2)', function (): void {
    verifyPlaceholder($this);

    expect(fn () => app(CreateVerifiedFacilityAction::class)->handle(
        facilityData('Kananga Health Center Two'),
        $this->admin,
        $this->placeholder->fresh(),
    ))->toThrow(ValidationException::class);
});

it('is for app administrators only (R3.1)', function (): void {
    $notAdmin = User::factory()->create(['status' => 'VERIFIED', 'verified_at' => now()]);

    expect(fn () => app(CreateVerifiedFacilityAction::class)->handle(facilityData('Albuera Medical Center'), $notAdmin))
        ->toThrow(AuthorizationException::class);
});

it('no longer treats the frozen facility as a placeholder to rename (R3.2)', function (): void {
    verifyPlaceholder($this);

    $renamer = app(RenameUnverifiedFacilityAction::class);

    expect(fn () => $renamer->asStaff($this->placeholder->fresh(), 'Kananga Helth Center', $this->staff))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $renamer->asAppAdministrator($this->placeholder->fresh(), 'Kananga Helth Center', $this->admin))
        ->toThrow(AuthorizationException::class);
});

it('keeps the name owned by the verified facility, so it cannot be registered again (R3.2)', function (): void {
    verifyPlaceholder($this);

    expect(fn () => app(CreateUnverifiedFacilityAction::class)->handle('kananga  HEALTH center', $this->staff))
        ->toThrow(ValidationException::class);
});

it('refuses to create a facility, or to verify an unverified one, with no logo (R3.1, B65)', function (bool $verifying): void {
    $before = BsfVerified::query()->count();

    expect(fn () => app(CreateVerifiedFacilityAction::class)->handle(
        [...facilityData('Kananga Health Center'), 'logo_img' => null],
        $this->admin,
        $verifying ? $this->placeholder : null,
    ))->toThrow(ValidationException::class);

    expect(BsfVerified::query()->count())->toBe($before)
        ->and($this->placeholder->fresh()->isPromoted())->toBeFalse();
})->with(['a new facility' => [false], 'an unverified facility' => [true]]);

it('verifies a chosen unverified facility from the admin create form (R3.2)', function (): void {
    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(CreateBsfVerified::class)
        ->fillForm([
            ...facilityData('Kananga Health Center'),
            'logo_img' => F::logo(),
            'promote_from_bsf_id' => $this->placeholder->bsf_id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect($this->placeholder->fresh()->isPromoted())->toBeTrue()
        ->and(BsfVerified::query()->count())->toBe(2);
});

it('takes back the prefilled names when the unverified facility is deselected, unless they were edited (R3.2)', function (): void {
    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(['promote_from_bsf_id' => $this->placeholder->bsf_id])
        ->assertFormSet(['full_name' => 'Kananga Health Center', 'display_name' => 'Kananga Health Center'])
        ->fillForm(['promote_from_bsf_id' => null])
        ->assertFormSet(['full_name' => null, 'display_name' => null])
        ->fillForm(['promote_from_bsf_id' => $this->placeholder->bsf_id])
        ->fillForm(['display_name' => 'Kananga Municipal Health Center'])
        ->fillForm(['promote_from_bsf_id' => null])
        ->assertFormSet(['full_name' => null, 'display_name' => 'Kananga Municipal Health Center']);
});
