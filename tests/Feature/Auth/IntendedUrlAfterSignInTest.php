<?php

use App\Auth\Responses\RequirePasswordChangeLoginResponse;
use App\Filament\Auth\AcceptTerms;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Str;

/*
 * R1.6 - after signing in, an address left in the browser from another panel or another facility is not followed.
 */

function staffOfFacility(BsfVerified $facility): User
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
        'require_pw_change' => false,
        'termsconditions_consented' => true,
    ]);

    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $facility->id,
        'role' => 'STAFF',
        'suspended' => false,
        'created_by' => $user->id,
        'updated_by' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

function signInResponseFor(User $staff, string $intended): string
{
    test()->actingAs($staff, 'facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    session(['url.intended' => $intended]);

    return (new RequirePasswordChangeLoginResponse)->toResponse(request())->headers->get('Location');
}

it('follows an address inside the facility the person signs in to (R1.6)', function (): void {
    $own = BsfVerified::factory()->create(['status' => 'ACTIVE']);
    $staff = staffOfFacility($own);
    $page = AcceptTerms::getUrl(panel: 'facility', tenant: $own);

    expect(signInResponseFor($staff, $page))->toBe($page);
});

it('does not follow an address inside another facility (R1.6)', function (): void {
    $own = BsfVerified::factory()->create(['status' => 'ACTIVE']);
    $other = BsfVerified::factory()->create(['status' => 'ACTIVE']);
    $staff = staffOfFacility($own);

    $location = signInResponseFor($staff, AcceptTerms::getUrl(panel: 'facility', tenant: $other));

    expect($location)->toBe(Filament::getUrl())
        ->and($location)->not->toContain($other->slug);
});

it('does not follow an address that belongs to another panel (R1.6)', function (): void {
    $own = BsfVerified::factory()->create(['status' => 'ACTIVE']);
    $staff = staffOfFacility($own);

    expect(signInResponseFor($staff, url('/admin/audits')))->toBe(Filament::getUrl());
});
