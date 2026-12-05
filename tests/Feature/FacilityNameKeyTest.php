<?php

use App\Models\BloodServiceFacility;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Models\User;
use App\Support\FacilityNameKey;
use Illuminate\Database\UniqueConstraintViolationException;

/*
 * R3.2 — a facility's display name is stored once, on the shared facility
 * row, and is unique across verified and unverified facilities. The key that
 * enforces it ignores case, accents, punctuation and spacing and nothing else.
 */

beforeEach(function (): void {
    // created_by / updated_by on a facility come from whoever is signed in.
    $this->actingAs(User::factory()->create(['status' => 'VERIFIED', 'verified_at' => now()]));
});

it('reduces a name to a key that ignores case, punctuation, accents and spacing (R3.2)', function (): void {
    expect(FacilityNameKey::for('  Ormoc  District   Hospital '))->toBe('ormoc district hospital')
        ->and(FacilityNameKey::for('ORMOC DISTRICT HOSPITAL'))->toBe('ormoc district hospital')
        ->and(FacilityNameKey::for('Ormoc Dist. Hospital'))->toBe('ormoc dist hospital')
        ->and(FacilityNameKey::for("St. Joseph's Clinic"))->toBe('st joseph s clinic')
        ->and(FacilityNameKey::for('OSPA - FMC'))->toBe('ospa fmc')
        ->and(FacilityNameKey::for('Dr. A & B Clinic'))->toBe('dr a and b clinic');
});

it('does not drop descriptive words, so different facilities keep different keys (R3.2)', function (): void {
    expect(FacilityNameKey::for('Ormoc District Hospital'))
        ->not->toBe(FacilityNameKey::for('Ormoc District Medical Center'));
});

it('keeps the display name on the shared facility row for both kinds (R3.2)', function (): void {
    $verified = BsfVerified::factory()->create(['display_name' => 'Shared Name Verified']);
    $facility = BloodServiceFacility::create(['full_name' => 'Outside Clinic Full Name', 'display_name' => 'Outside Clinic']);
    $unverified = BsfUnverified::create(['bsf_id' => $facility->id, 'display_name' => 'Outside Clinic']);

    expect($verified->fresh()->bsf->display_name)->toBe('Shared Name Verified')
        ->and($verified->fresh()->display_name)->toBe('Shared Name Verified')
        ->and($unverified->fresh()->display_name)->toBe('Outside Clinic');
});

it('refuses an unverified name that matches a verified facility however it is typed (R3.2)', function (): void {
    BsfVerified::factory()->create(['display_name' => 'Gatchalian Medical Center']);

    expect(fn () => BloodServiceFacility::create([
        'full_name' => 'Some other full name',
        'display_name' => 'gatchalian  medical center.',
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('refuses the same name twice among unverified facilities (R3.2)', function (): void {
    BloodServiceFacility::create(['full_name' => 'Albuera Rural Health Unit', 'display_name' => 'Albuera RHU']);

    expect(fn () => BloodServiceFacility::create([
        'full_name' => 'Albuera Rural Health Unit (2)',
        'display_name' => 'ALBUERA  RHU',
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('defaults the display name to the full name when only that is given (R3.2)', function (): void {
    $facility = BloodServiceFacility::create(['full_name' => 'Kananga Health Center']);

    expect($facility->display_name)->toBe('Kananga Health Center')
        ->and($facility->name_key)->toBe('kananga health center');
});

it('keeps where, orderBy and pluck on display_name working for the role models (R3.2)', function (): void {
    BsfVerified::factory()->create(['display_name' => 'Zeta Bank']);
    BsfVerified::factory()->create(['display_name' => 'Alpha Bank']);

    expect(BsfVerified::query()->where('display_name', 'Alpha Bank')->count())->toBe(1)
        ->and(BsfVerified::query()->where('display_name', 'like', '%Bank')->count())->toBe(2)
        ->and(BsfVerified::query()->orderBy('display_name')->pluck('display_name')->values()->all())
        ->toBe(['Alpha Bank', 'Zeta Bank'])
        ->and(BsfVerified::query()->orderBy('display_name', 'desc')->first()->display_name)->toBe('Zeta Bank');
});

it('renames through the role model and updates the shared row (R3.2)', function (): void {
    $verified = BsfVerified::factory()->create(['display_name' => 'Old Name']);

    $verified->update(['display_name' => 'New Name']);

    expect($verified->fresh()->bsf->display_name)->toBe('New Name')
        ->and(BloodServiceFacility::query()->where('name_key', 'new name')->exists())->toBeTrue()
        ->and(BloodServiceFacility::query()->where('name_key', 'old name')->exists())->toBeFalse();
});
