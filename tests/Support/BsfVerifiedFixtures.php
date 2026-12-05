<?php

namespace Tests\Support;

use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Models\BsfVerified;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The one verified-facility fixture the three BsfVerified form tests share.
 *
 * The create/edit pages take a seven-field form and the tests all fill the same
 * one, so it is written here once instead of under a third name.
 */
class BsfVerifiedFixtures
{
    /**
     * Sign in an app admin on the admin panel, which is what the create/edit
     * pages require, and seed the audit action types they record against.
     */
    public static function actingAsAdmin(object $test): void
    {
        (new AuditActionTypeSeeder)->run();

        $admin = User::factory()->withAppAdmin()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
        $test->actingAs($admin);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public static function logo(): UploadedFile
    {
        Storage::fake('public');

        return UploadedFile::fake()->image('logo.png', 120, 120);
    }

    /** @param  array<string, mixed>  $overrides */
    public static function form(array $overrides = []): array
    {
        return [
            'full_name' => 'Ormoc City Blood Bank',
            'display_name' => 'Ormoc City Blood Bank',
            'kind' => BsfKind::BloodBank->value,
            'status' => BsfStatus::Active->value,
            'latitude' => 11.0042,
            'longitude' => 124.6113,
            'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
            // B65: a facility is created with a logo. A real upload on a faked disk, which the form stores, so a test
            // never writes into storage/app/public. A test that calls the action directly passes a stored path instead.
            'logo_img' => self::logo(),
            ...$overrides,
        ];
    }

    /** @param  array<string, mixed>  $overrides */
    public static function record(string $displayName, array $overrides = []): BsfVerified
    {
        return BsfVerified::factory()->create([
            'kind' => BsfKind::BloodBank->value,
            'status' => BsfStatus::Active->value,
            'display_name' => $displayName,
            'latitude' => 11.0042,
            'longitude' => 124.6113,
            'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
            ...$overrides,
        ]);
    }

    /** @return array<int, array{day: string, open: string, close: string}> */
    public static function window(string $day = 'Monday'): array
    {
        return [['day' => $day, 'open' => '08:00:00', 'close' => '17:00:00']];
    }
}
