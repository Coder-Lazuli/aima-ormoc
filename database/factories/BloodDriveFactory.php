<?php

namespace Database\Factories;

use App\Models\BloodDrive;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BloodDrive>
 */
class BloodDriveFactory extends Factory
{
    protected $model = BloodDrive::class;

    public function definition(): array
    {
        $start = now()->addWeek();

        return [
            'venue_name' => 'Ormoc City Hall',
            'venue_latitude' => 11.0059,
            'venue_longitude' => 124.6075,
            'complete_address' => 'Rizal St, Ormoc City, Leyte',
            'start' => $start,
            'end' => $start->copy()->addHours(8),
            'organization_partners' => null,
            'cancelled_at' => null,
            'cancelled_by' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (BloodDrive $drive): void {
            // ??= so a caller that supplies its own host or creator keeps it.
            // The migration makes headed_by_verified_bsf and created_by NOT NULL
            // with foreign keys, and created_by is a UUID FK to
            // bsf_staff_accounts whose column comment says "must be ADMIN", so
            // the default is an administrator of the host facility.
            $host = $drive->headed_by_verified_bsf === null
                ? BsfVerified::factory()->bloodBank()->create()
                : null;

            $drive->headed_by_verified_bsf ??= $host?->id;

            $drive->created_by ??= BsfStaffAccount::factory()
                ->administrator()
                ->create(['bsf_verified_id' => $drive->headed_by_verified_bsf])
                ->getKey();
        });
    }

    public function hostedBy(BsfVerified $host): static
    {
        return $this->state(fn (array $attributes) => [
            'headed_by_verified_bsf' => $host->getKey(),
        ]);
    }

    /** A drive whose window has already closed, for "the drive has finished" rules. */
    public function finished(): static
    {
        return $this->state(fn (array $attributes) => [
            'start' => now()->subDays(2),
            'end' => now()->subDay(),
        ]);
    }

    public function ongoing(): static
    {
        return $this->state(fn (array $attributes) => [
            'start' => now()->subHour(),
            'end' => now()->addHour(),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes) => [
            'cancelled_at' => now(),
            'cancelled_by' => Str::uuid(),
        ]);
    }
}
