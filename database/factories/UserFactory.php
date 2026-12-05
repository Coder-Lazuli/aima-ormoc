<?php

namespace Database\Factories;

use App\Models\AppAdminAccount;
use App\Models\Contact;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    public function definition(): array
    {
        return [
            'password' => static::$password ??= Hash::make('password'),
            'status' => 'UNVERIFIED',
            'verified_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (User $user): void {
            // A caller that passes its own profile_id in keeps it; otherwise
            // mint one. ProfileFactory already covers sex, birthdate and the
            // barangay_id FK that users.profile_id requires.
            if ($user->profile_id === null) {
                $user->profile_id = Profile::factory()->create()->id;
            }
        });
    }

    /**
     * Make the user an app administrator.
     *
     * Opt-in rather than automatic, for the same reason as withContact(): the
     * schema does not make every user an admin, so minting one by default
     * silently defeated the authorization tests that need a genuinely
     * non-admin actor - an admin-only page correctly returned 200 for a
     * "non-admin" that the factory had quietly promoted. Tests that need an
     * admin ask for one explicitly.
     */
    public function withAppAdmin(bool $suspended = false): static
    {
        return $this->afterCreating(function (User $user) use ($suspended): void {
            // created_by/updated_by are self-referencing FKs on
            // app_admin_accounts. A factory-made admin is a root account with no
            // creator, so it points at its own id - the same convention
            // AppAdminSeeder uses for the first admin. A random uuid here would
            // violate the constraint the deferred-foreign-keys migration adds.
            $adminId = (string) Str::uuid();

            AppAdminAccount::create([
                'id' => $adminId,
                'user_id' => $user->id,
                'suspended' => $suspended,
                'created_by' => $adminId,
                'updated_by' => $adminId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    /**
     * Attach a verified email contact to the user.
     *
     * Opt-in rather than automatic: nothing in the schema makes a user own a
     * contact, so minting one by default put an invisible row into every test
     * that made a user, which is noise for the many tests that never touch
     * contacts. Tests that sign in by email or assert on a user's contact
     * chain ask for it explicitly.
     */
    public function withContact(?string $address = null): static
    {
        return $this->afterCreating(function (User $user) use ($address): void {
            Contact::create([
                'contact' => $address ?? fake()->unique()->safeEmail(),
                'kind' => 'EMAIL',
                'claiming_user_id' => $user->id,
                'user_claimed_at' => now(),
                'verified_at' => now(),
                'created_at' => now(),
            ]);
        });
    }

    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'verified_at' => null,
        ]);
    }
}
