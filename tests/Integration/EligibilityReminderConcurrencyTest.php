<?php

use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\DonorAccount;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\BloodUnitFixtures as T;
use Tests\TestCase;

/**
 * Cross-process fixtures must be committed. This suite deliberately uses
 * migration isolation, outside Feature's shared RefreshDatabase transaction.
 */
uses(TestCase::class, DatabaseMigrations::class);

it('creates one reminder when two Artisan processes evaluate the same donor', function (): void {
    T::seedReferenceData();
    $user = T::user(T::profile());
    $donor = T::donor($user->profile);
    DonorAccount::factory()->create(['user_id' => $user->id]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id, 'status' => DonationAttemptStatus::Donated,
        'ended_at' => now()->subDays(100),
    ]);
    DonationAttemptTimeline::create([
        'donation_attempt_id' => $attempt->id, 'action' => DonationAction::Donated,
        'recorded_by' => $attempt->created_by, 'occured_at' => now()->subDays(100),
    ]);
    $connection = config('database.connections.'.DB::getDefaultConnection());
    $environment = [
        'APP_ENV' => 'testing', 'APP_TIMEZONE' => 'Asia/Manila',
        'DB_CONNECTION' => DB::getDefaultConnection(), 'DB_DATABASE' => $connection['database'],
        'DB_HOST' => $connection['host'], 'DB_PORT' => (string) $connection['port'],
        'DB_USERNAME' => $connection['username'], 'DB_PASSWORD' => $connection['password'],
        'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
    ];
    $workers = [
        new Process([PHP_BINARY, 'artisan', 'donors:remind-eligibility', '--no-interaction'], base_path(), $environment, timeout: 60),
        new Process([PHP_BINARY, 'artisan', 'donors:remind-eligibility', '--no-interaction'], base_path(), $environment, timeout: 60),
    ];

    foreach ($workers as $worker) {
        $worker->start();
    }
    foreach ($workers as $worker) {
        $worker->wait();
        expect($worker->getExitCode())->toBe(0);
    }

    $this->assertDatabaseCount('notifications', 1);
    $this->assertDatabaseCount('notification_audience', 1);
    $this->assertDatabaseCount('donor_eligibility_reminders', 1);
});
