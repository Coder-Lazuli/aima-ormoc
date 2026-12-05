<?php

use App\Enums\BsfStaffRole;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Tests\Support\DonationAttemptTestSupport as T;

/*
 * R1.16 — the address picker fetches one province's cities and barangays from
 * this endpoint. It answers every signed-in user, on whichever guard they signed
 * in with: it carries only the public list of places, and the people who use an
 * address picker are not only those who can register accounts (a walk-in donor
 * is added by plain staff, and a donor will be able to change their own address).
 */

it('answers a facility staff member signed in on the facility guard alone (R1.16)', function (): void {
    $staff = T::user(T::profile('Plain', 'Staff'));
    T::staff($staff, T::facility('Ormoc Blood Bank'), BsfStaffRole::Staff->value);

    // Signed in on the facility guard only, with the default guard left as it
    // is in production. `actingAs($user, 'facility')` would also switch the
    // default guard and hide exactly this case.
    Auth::guard('facility')->login($staff);
    expect(Auth::getDefaultDriver())->not->toBe('facility');

    $this->getJson(route('locations.province', ['province' => 'Leyte']))
        ->assertOk()
        ->assertJsonStructure(['cities', 'barangays']);
});

it('answers a signed-in user who can grant no access (R1.16)', function (): void {
    $this->actingAs(User::factory()->create())
        ->getJson(route('locations.province', ['province' => 'Leyte']))
        ->assertOk();
});

it('still refuses a guest (R1.16)', function (): void {
    $this->getJson(route('locations.province', ['province' => 'Leyte']))->assertUnauthorized();
});

it('still 404s a province that is not on the list (R1.16)', function (): void {
    Auth::guard('facility')->login(T::user(T::profile('Any', 'Staff')));

    $this->getJson(route('locations.province', ['province' => 'Atlantis']))->assertNotFound();
});
