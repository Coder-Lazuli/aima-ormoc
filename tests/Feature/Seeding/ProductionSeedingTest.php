<?php

use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;

it('seeds the reference data and the first admin only, in every environment: no facilities, donors or demo accounts (R1.17)', function (string $environment): void {
    // Even with more administrators filled in (APP_ADMIN_2_*), the one seeder makes the first alone.
    config(['seeding.extra_admins' => [2 => [
        'email' => 'second.admin@example.org', 'password' => 'a-long-test-password', 'first_name' => 'Second', 'middle_name' => '',
        'last_name' => 'Administrator', 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1970-02-02',
        'province' => 'Leyte', 'city' => 'Ormoc City', 'barangay' => 'Cogon Combado',
    ]]]);

    $original = app()['env'];
    app()['env'] = $environment;

    try {
        // Run the seeder directly: the db:seed command asks for confirmation in production.
        (new DatabaseSeeder)->setContainer(app())->run();
    } finally {
        app()['env'] = $original;
    }

    expect(User::query()->count())->toBe(1)
        ->and(BsfVerified::query()->count())->toBe(0)
        ->and(Donor::query()->count())->toBe(0)
        ->and(Contact::query()->where('contact', 'second.admin@example.org')->exists())->toBeFalse();
})->with(['testing', 'production']);
