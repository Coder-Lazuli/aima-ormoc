<?php

use App\Actions\CreateUnverifiedFacilityAction;
use App\Enums\BsfStatus;
use App\Exceptions\SimilarFacilityExists;
use App\Models\Audit;
use App\Models\BloodServiceFacility;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Models\User;
use App\Services\Facilities\FacilityNameMatcher;
use Database\Seeders\AuditActionTypeSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R3.2 — registering a facility that is outside Aima Ormoc, and finding the
 * one a typed name might already be.
 */

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
    T::seedReferenceData();

    // created_by / updated_by on a facility come from whoever is signed in.
    $this->actingAs(User::factory()->create(['status' => 'VERIFIED', 'verified_at' => now()]));

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Ana', 'Staff')), $this->bank, 'STAFF');
});

function matchNames(object $matches): array
{
    return $matches->pluck('name')->all();
}

// --- matcher -----------------------------------------------------------

it('finds a verified facility typed with an abbreviation or a typo (R3.2)', function (): void {
    BsfVerified::factory()->create(['display_name' => 'Gatchalian Medical Center']);
    BsfVerified::factory()->create(['display_name' => 'Ormoc District Hospital']);

    $matcher = app(FacilityNameMatcher::class);

    expect(matchNames($matcher->matches('Gatchalian Medical Ctr')))->toContain('Gatchalian Medical Center')
        ->and(matchNames($matcher->matches('Ormoc Dist. Hospital')))->toContain('Ormoc District Hospital')
        ->and(matchNames($matcher->matches('Gatchalian Medcal Center')))->toContain('Gatchalian Medical Center')
        ->and(matchNames($matcher->matches('Ormoc Hospital District')))->toContain('Ormoc District Hospital');
});

it('searches verified and unverified facilities together and says which is which (R3.2)', function (): void {
    $outside = BloodServiceFacility::create(['full_name' => 'Albuera Rural Health Unit', 'display_name' => 'Albuera RHU']);
    BsfUnverified::create(['bsf_id' => $outside->id]);
    BsfVerified::factory()->create(['display_name' => 'Albuera Medical Center']);

    $byName = app(FacilityNameMatcher::class)->matches('Albuera')->keyBy('name');

    expect($byName)->toHaveKeys(['Albuera RHU', 'Albuera Medical Center'])
        ->and($byName['Albuera RHU']['verified'])->toBeFalse()
        ->and($byName['Albuera Medical Center']['verified'])->toBeTrue();
});

it('does not suggest an unrelated facility (R3.2)', function (): void {
    BsfVerified::factory()->create(['display_name' => 'Gatchalian Medical Center']);

    expect(matchNames(app(FacilityNameMatcher::class)->matches('Kananga Community Clinic')))->toBe([]);
});

it('ranks the closest facility first and caps the list (R3.2)', function (): void {
    foreach (['Ormoc District Hospital', 'Ormoc Doctors Hospital', 'Ormoc City Hospital'] as $name) {
        BsfVerified::factory()->create(['display_name' => $name]);
    }

    $matches = app(FacilityNameMatcher::class)->matches('Ormoc District Hospital', limit: 2);

    expect($matches)->toHaveCount(2)
        ->and($matches->first()['name'])->toBe('Ormoc District Hospital')
        ->and($matches->first()['score'])->toBe(1.0);
});

// --- action ------------------------------------------------------------

it('lets any staff of an active facility register an unverified facility (R3.2)', function (): void {
    $unverified = app(CreateUnverifiedFacilityAction::class)->handle('  Kananga   Health Center ', $this->staff);

    expect($unverified->display_name)->toBe('Kananga Health Center')
        ->and($unverified->created_by)->toBe($this->staff->user_id)
        ->and(BloodServiceFacility::where('full_name', 'Kananga Health Center')->exists())->toBeTrue();
});

it('records the creation in the audit log as unverified (R3.2)', function (): void {
    app(CreateUnverifiedFacilityAction::class)->handle('Kananga Health Center', $this->staff);

    $audit = Audit::query()->latest('id')->firstOrFail();

    expect($audit->details)->toBe(['verified' => false])
        ->and($audit->subject_type)->toBe('blood_service_facilities');
});

it('refuses staff of a suspended facility (R3.2)', function (): void {
    $this->bank->update(['status' => BsfStatus::Suspended]);

    expect(fn () => app(CreateUnverifiedFacilityAction::class)->handle('Kananga Health Center', $this->staff->fresh()))
        ->toThrow(AuthorizationException::class);
});

it('refuses a suspended staff account (R3.2)', function (): void {
    $this->staff->forceFill(['suspended' => true])->save();

    expect(fn () => app(CreateUnverifiedFacilityAction::class)->handle('Kananga Health Center', $this->staff->fresh()))
        ->toThrow(AuthorizationException::class);
});

it('refuses a name that is already a facility however it is typed (R3.2)', function (): void {
    expect(fn () => app(CreateUnverifiedFacilityAction::class)->handle('ormoc  BLOOD bank.', $this->staff))
        ->toThrow(ValidationException::class);
});

it('asks for confirmation when a name looks like an existing facility, then allows it (R3.2)', function (): void {
    BsfVerified::factory()->create(['display_name' => 'Gatchalian Medical Center']);
    $action = app(CreateUnverifiedFacilityAction::class);

    try {
        $action->handle('Gatchalian Medical Ctr', $this->staff);
        $this->fail('Expected a similar-facility confirmation.');
    } catch (SimilarFacilityExists $exception) {
        expect($exception->matches->pluck('name')->all())->toContain('Gatchalian Medical Center')
            ->and(BloodServiceFacility::where('full_name', 'Gatchalian Medical Ctr')->exists())->toBeFalse();
    }

    $created = $action->handle('Gatchalian Medical Ctr', $this->staff, confirmedDistinct: true);

    expect($created->display_name)->toBe('Gatchalian Medical Ctr');
});

it('still refuses an exact duplicate even when the caller says it is different (R3.2)', function (): void {
    BsfVerified::factory()->create(['display_name' => 'Gatchalian Medical Center']);

    expect(fn () => app(CreateUnverifiedFacilityAction::class)->handle('gatchalian medical center', $this->staff, confirmedDistinct: true))
        ->toThrow(ValidationException::class);
});

it('rejects an empty or punctuation-only name (R3.2)', function (): void {
    expect(fn () => app(CreateUnverifiedFacilityAction::class)->handle('   ', $this->staff))
        ->toThrow(ValidationException::class);

    expect(fn () => app(CreateUnverifiedFacilityAction::class)->handle('...', $this->staff))
        ->toThrow(ValidationException::class);
});

it('does not ask for confirmation for a merely similar name at Ormoc scale (R3.2)', function (): void {
    BsfVerified::factory()->create(['display_name' => 'Ormoc District Hospital']);

    $action = app(CreateUnverifiedFacilityAction::class);

    // Shares the city and the kind of place, but is a different facility.
    expect($action->handle('Ormoc Doctors Hospital', $this->staff)->display_name)->toBe('Ormoc Doctors Hospital')
        ->and($action->handle('Albuera Rural Health Unit', $this->staff)->display_name)->toBe('Albuera Rural Health Unit')
        ->and($action->handle('Kananga Rural Health Unit', $this->staff)->display_name)->toBe('Kananga Rural Health Unit');
});

it('still suggests a merely similar name without holding it (R3.2)', function (): void {
    BsfVerified::factory()->create(['display_name' => 'Ormoc District Hospital']);

    $matcher = app(FacilityNameMatcher::class);

    expect(matchNames($matcher->matches('Ormoc Doctors Hospital')))->toContain('Ormoc District Hospital')
        ->and($matcher->likelyDuplicates('Ormoc Doctors Hospital'))->toHaveCount(0);
});

it('holds an abbreviation, a typo or reordered words of the same name (R3.2)', function (): void {
    BsfVerified::factory()->create(['display_name' => 'Ormoc District Hospital']);

    $matcher = app(FacilityNameMatcher::class);

    foreach (['Ormoc Dist. Hospital', 'Ormoc Distict Hospital', 'District Hospital Ormoc'] as $typed) {
        expect(matchNames($matcher->likelyDuplicates($typed)))->toContain('Ormoc District Hospital');
    }
});
