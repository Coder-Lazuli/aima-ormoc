<?php

use App\Filament\Pages\Auth\AccountSettings;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

/*
 * R1.8's forced password change no longer asks for the current password.
 *
 * The project owner directed that the field be dropped from this path and that
 * the server rely on the authenticated session instead. These tests pin that
 * decision so it can't regress silently in either direction: the field must not
 * come back on the forced path, and it must NOT disappear from the voluntary
 * path, where a long-lived session still needs the re-authentication step.
 */

function appAdminWith(bool $requirePwChange): User
{
    $user = User::factory()->withAppAdmin()->create([
        'password' => Hash::make('original-password'),
        'status' => 'UNVERIFIED',
        'require_pw_change' => $requirePwChange,
        'termsconditions_consented' => true,
    ]);

    test()->actingAs($user, 'web');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return $user->fresh();
}

/**
 * The names of the form's own components, in order, with the notice filtered out.
 *
 * @return list<string>
 */
/**
 * Assert on the rendered form using Livewire's own field assertions rather than
 * walking the schema's component list.
 *
 * Walking getComponents() proved unreliable here — it does not surface every
 * component the page actually renders — which would have made these two tests
 * pass or fail for reasons unrelated to the behavior they are pinning.
 */
it('omits the current password field while a forced password change is required', function (): void {
    appAdminWith(requirePwChange: true);

    Livewire::test(AccountSettings::class)
        ->assertFormFieldDoesNotExist('currentPassword')
        ->assertFormFieldExists('password')
        ->assertFormFieldExists('passwordConfirmation');
});

it('still offers the current password field on the voluntary account settings path', function (): void {
    appAdminWith(requirePwChange: false);

    Livewire::test(AccountSettings::class)
        ->assertFormFieldExists('currentPassword');
});

it('still rejects a confirmation that does not match the new password', function (): void {
    // Showing the field earlier must not weaken the match check: the same()
    // rule lives on the password field itself, not on visibility.
    appAdminWith(requirePwChange: true);

    Livewire::test(AccountSettings::class)
        ->set('data.password', 'first-new-password')
        ->set('data.passwordConfirmation', 'a-different-password')
        ->call('save')
        ->assertHasFormErrors(['password']);
});

it('refuses to reuse the current password on the forced change path', function (): void {
    // The current password is never submitted on this path, so the check has to
    // run against the stored hash server-side rather than comparing two fields.
    $user = appAdminWith(requirePwChange: true);

    Livewire::test(AccountSettings::class)
        ->set('data.password', 'original-password')
        ->set('data.passwordConfirmation', 'original-password')
        ->call('save')
        ->assertHasFormErrors(['password']);

    // The account must not be left half-changed: the flag stays set and the
    // stored hash is untouched.
    $user->refresh();

    expect($user->require_pw_change)->toBeTrue()
        ->and(Hash::check('original-password', $user->password))->toBeTrue();
});

it('refuses to reuse the current password on the voluntary change path', function (): void {
    $user = appAdminWith(requirePwChange: false);

    Livewire::test(AccountSettings::class)
        ->set('data.currentPassword', 'original-password')
        ->set('data.password', 'original-password')
        ->set('data.passwordConfirmation', 'original-password')
        ->call('save')
        ->assertHasFormErrors(['password']);

    $user->refresh();

    expect(Hash::check('original-password', $user->password))->toBeTrue();
});

it('completes the forced change without any current password being submitted', function (): void {
    $user = appAdminWith(requirePwChange: true);

    Livewire::test(AccountSettings::class)
        ->set('data.password', 'A-brand-new-pass-1')
        ->set('data.passwordConfirmation', 'A-brand-new-pass-1')
        ->call('save')
        ->assertHasNoFormErrors();

    $user->refresh();

    expect($user->require_pw_change)->toBeFalse()
        ->and(Hash::check('A-brand-new-pass-1', $user->password))->toBeTrue();
});

it('still refuses a wrong current password on the voluntary path', function (): void {
    appAdminWith(requirePwChange: false);

    Livewire::test(AccountSettings::class)
        ->set('data.currentPassword', 'definitely-not-the-password')
        ->set('data.password', 'Another-new-pass-1')
        ->set('data.passwordConfirmation', 'Another-new-pass-1')
        ->call('save')
        ->assertHasFormErrors(['currentPassword']);
});
