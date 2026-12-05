<?php

namespace Database\Seeders;

use App\Models\AppAdminAccount;
use App\Models\Contact;
use App\Models\Profile;
use App\Models\User;
use App\Support\BarangayReference;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class AppAdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = env('APP_ADMIN_EMAIL');
        $password = env('APP_ADMIN_PASSWORD');

        if (! $email || ! $password) {
            throw new RuntimeException('Set APP_ADMIN_EMAIL and APP_ADMIN_PASSWORD before seeding the app admin.');
        }

        $this->seedAdmin($email, $password, [
            'province' => env('APP_ADMIN_PROVINCE'),
            'city' => env('APP_ADMIN_CITY'),
            'barangay' => env('APP_ADMIN_BARANGAY'),
            'last_name' => env('APP_ADMIN_LAST_NAME'),
            'first_name' => env('APP_ADMIN_FIRST_NAME'),
            'middle_name' => env('APP_ADMIN_MIDDLE_NAME', ''),
            'suffix' => env('APP_ADMIN_SUFFIX'),
            'sex' => env('APP_ADMIN_SEX', 'MALE'),
            'birthdate' => env('APP_ADMIN_BIRTHDATE'),
        ]);
    }

    /**
     * One app administrator with a verified email contact. The first has no creator: $createdBy is the account that
     * made any other (the development seeders name the first administrator).
     *
     * @param  array<string, mixed>  $config  the person: names, suffix, sex, birthdate and the barangay's province, city and name
     */
    public function seedAdmin(string $email, string $password, array $config, ?string $createdBy = null): AppAdminAccount
    {
        return DB::transaction(function () use ($email, $password, $config, $createdBy): AppAdminAccount {
            $now = now();
            $barangay = BarangayReference::resolve(
                (string) $config['province'],
                (string) $config['city'],
                (string) $config['barangay'],
            );

            $profile = Profile::firstOrCreate([
                'last_name' => $config['last_name'],
                'first_name' => $config['first_name'],
                'middle_name' => $config['middle_name'],
                'birthdate' => $config['birthdate'],
            ], [
                'profile_img' => null,
                'suffix' => $config['suffix'] ?: null,
                'sex' => $config['sex'],
                'barangay_id' => $barangay->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $profile->update(['barangay_id' => $barangay->id, 'updated_at' => $now]);

            $user = User::firstOrNew(['profile_id' => $profile->id]);
            $user->fill([
                'password' => $password,
                'require_pw_change' => false,
                // Whoever installs the system vouches for the administrator's email, so it is seeded verified:
                // someone with a password always has a verified contact (R1.21). The device code at
                // first sign-in still applies, because the device is not trusted yet.
                'status' => 'VERIFIED',
                'termsconditions_consented' => true,
                'verified_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $user->save();

            $contact = Contact::firstOrNew(['contact' => $email]);
            $contact->fill([
                'kind' => 'EMAIL',
                'claiming_user_id' => $user->id,
                'user_claimed_at' => $now,
                'verified_at' => $now,
                'notify' => false,
                'created_at' => $now,
            ]);
            $contact->save();

            $admin = AppAdminAccount::firstOrNew(['user_id' => $user->id]);
            $adminId = $admin->id ?? (string) Str::uuid();
            $admin->fill(
                [
                    'id' => $adminId,
                    'suspended' => false,
                    'created_by' => $createdBy,
                    'created_at' => $admin->created_at ?? $now,
                    'updated_by' => $adminId,
                    'updated_at' => $now,
                ]
            );
            $admin->save();

            return $admin;
        });
    }
}
