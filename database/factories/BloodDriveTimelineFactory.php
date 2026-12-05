<?php

namespace Database\Factories;

use App\Enums\BloodDriveAction;
use App\Models\BloodDrive;
use App\Models\BloodDriveTimeline;
use App\Models\BsfStaffAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BloodDriveTimeline>
 */
class BloodDriveTimelineFactory extends Factory
{
    protected $model = BloodDriveTimeline::class;

    public function definition(): array
    {
        return [
            'action' => BloodDriveAction::Created->value,
            'description' => 'Drive created.',
            // R5.3-TAC9: only the three partner-response actions carry this, and
            // the default here is a host action, so it starts null.
            'partner_bsf_id' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (BloodDriveTimeline $row): void {
            $drive = $row->blood_drive_id === null
                ? BloodDrive::factory()->create()
                : null;

            $row->blood_drive_id ??= $drive?->getKey();

            // R5.3-TAC7: recorded_by is ADMINISTRATOR-only - the host's admin for
            // every action except the partner's own responses. The drive
            // factory already mints an administrator of its host, so the
            // default resolves to that one rather than a third account.
            $row->recorded_by ??= BsfStaffAccount::query()
                ->where('bsf_verified_id', $row->blood_drive_id)
                ->where('role', 'ADMINISTRATOR')
                ->value('id')
                ?? BsfStaffAccount::factory()->administrator()->create()->getKey();
        });
    }

    public function action(BloodDriveAction $action): static
    {
        return $this->state(fn (array $attributes) => [
            'action' => $action->value,
        ]);
    }
}
