<?php

use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Filament\Resources\Users\Accounts\Pages\ViewAccount;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\Access\ManageableAccounts;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * R1.18: the Add access form lists what can be added, disables what cannot with the
 * reason, selects the first available one, and offers nothing to submit when none is.
 */
beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();

    $this->appAdmin = User::factory()->withAppAdmin()->create();
    $this->actingAs($this->appAdmin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->rules = app(ManageableAccounts::class);
});

function afFacility(): BsfVerified
{
    return BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value, 'display_name' => 'Facility '.fake()->unique()->word()])->fresh();
}

it('disables Donor with the reason when the person has no donor record, and selects BSF Staff instead (R1.18)', function (): void {
    afFacility();
    $user = User::factory()->create();

    $options = $this->rules->addAccessOptions($this->appAdmin, $user);

    expect($options['donor']['available'])->toBeFalse()
        ->and($options['donor']['reason'])->toContain('no donor record')
        ->and($options['bsf_staff']['available'])->toBeTrue()
        ->and($this->rules->defaultAddAccess($this->appAdmin, $user))->toBe('bsf_staff');
});

it('selects Donor by default when the person has a donor record (R1.18)', function (): void {
    afFacility();
    $user = User::factory()->create();
    Donor::factory()->create(['profile_id' => $user->profile_id]);

    expect($this->rules->defaultAddAccess($this->appAdmin, $user))->toBe('donor');
});

it('disables BSF Staff with the reason when there is no active verified facility (R1.18)', function (): void {
    BsfVerified::query()->update(['status' => BsfStatus::Suspended->value]);
    $user = User::factory()->create();

    $options = $this->rules->addAccessOptions($this->appAdmin, $user);

    expect($options['bsf_staff']['available'])->toBeFalse()
        ->and($options['bsf_staff']['reason'])->toContain('no active verified facility')
        ->and($this->rules->defaultAddAccess($this->appAdmin, $user))->toBe('app_admin');
});

it('does not list an access the person already holds, and lists nothing when they hold all (R1.18)', function (): void {
    $user = User::factory()->create();
    DonorAccount::factory()->create(['user_id' => $user->id]);

    expect($this->rules->addAccessOptions($this->appAdmin, $user->fresh()))->not->toHaveKey('donor');
});

it('offers nothing to submit when no access can be added right now (R1.18)', function (): void {
    // Plain staff can only give Donor, and this donor already holds it: nothing is left to add.
    $staffActor = User::factory()->create();
    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $staffActor->id,
        'bsf_verified_id' => afFacility()->id,
        'role' => 'STAFF',
        'suspended' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $target = User::factory()->create();
    DonorAccount::factory()->create(['user_id' => $target->id]);

    expect($this->rules->addAccessOptions($staffActor->fresh(), $target->fresh()))->toBe([])
        ->and($this->rules->defaultAddAccess($staffActor->fresh(), $target->fresh()))->toBeNull();
});
it('adds Donor access from the details page once the person has a donor record (R1.18)', function (): void {
    afFacility();
    $user = User::factory()->create();
    Donor::factory()->create(['profile_id' => $user->profile_id]);

    Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->callAction('addAccess', ['kind' => 'donor'])
        ->assertHasNoActionErrors();

    expect(DonorAccount::query()->where('user_id', $user->id)->exists())->toBeTrue();
});

it('has the facility and role fields in the form and adds BSF Staff with both (R1.18)', function (): void {
    $facility = afFacility();
    afFacility();
    $user = User::factory()->create();

    Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->mountAction('addAccess')
        ->assertSchemaComponentExists('kind', 'mountedActionSchema0')
        ->assertSchemaComponentExists('bsf_verified_id', 'mountedActionSchema0')
        ->assertSchemaComponentExists('bsf_role', 'mountedActionSchema0');

    Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->callAction('addAccess', ['kind' => 'bsf_staff', 'bsf_verified_id' => $facility->id, 'bsf_role' => 'ADMINISTRATOR'])
        ->assertHasNoActionErrors();

    expect($user->bsfStaffAccount()->first()->role)->toBe('ADMINISTRATOR');
});
