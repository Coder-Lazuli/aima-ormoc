<?php

use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Filament\Donor\Pages\DonorProfile\Overview;
use App\Filament\Donor\Widgets\DonorDonationSummary;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

function donorOverviewUser(array $donorAttributes = []): User
{
    $user = User::factory()->create();
    DonorAccount::factory()->create(['user_id' => $user->id]);
    Donor::factory()->create(['profile_id' => $user->profile_id, ...$donorAttributes]);

    return $user;
}

function donorOverviewDonation(User $user, string $donatedAt): void
{
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $user->donor()->firstOrFail()->id,
        'status' => DonationAttemptStatus::Donated,
        'started_at' => $donatedAt,
        'ended_at' => $donatedAt,
    ]);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Donated,
        'recorded_by' => $attempt->created_by,
        'occured_at' => $donatedAt,
        'details' => ['reason' => 'OverviewPrivateStaffNoteSentinel'],
    ]);
}

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
});

it('shows the next donation status with a short screening note and no private staff notes', function (array $donorAttributes, string $donatedAt, string $nextDonation): void {
    $this->travelTo(now()->setDate(2026, 10, 12)->startOfDay());
    $user = donorOverviewUser($donorAttributes);
    donorOverviewDonation($user, $donatedAt);
    $this->actingAs($user, 'donor');

    Livewire::test(Overview::class)
        ->assertSeeTextInOrder(['Next donation', $nextDonation, 'Staff will check that you can donate when you arrive.'])
        ->assertDontSee('fi-callout', false)
        ->assertDontSee('OverviewPrivateStaffNoteSentinel')
        ->assertDontSee('Currently deferred');
})->with([
    'ready to return' => [[], '2026-07-14 10:00:00', 'Ready for screening'],
    'waiting after donation' => [[], '2026-07-15 10:00:00', 'Eligible from Oct 13, 2026'],
    'waiting until a staff date' => [['deferral_status' => 'TEMPORARY', 'deferred_until' => '2026-11-01'], '2026-07-14 10:00:00', 'Eligible from Nov 1, 2026'],
    'staff advice needed' => [['deferral_status' => 'INDEFINITE'], '2026-07-14 10:00:00', 'Speak with staff'],
    'permanent restriction' => [['deferral_status' => 'PERMANENT'], '2026-07-14 10:00:00', 'Speak with staff'],
]);

it('shows only the signed in donors summary and code on load and refresh', function (): void {
    $this->travelTo(now()->setDate(2026, 10, 12)->startOfDay());
    $user = donorOverviewUser();
    donorOverviewDonation($user, '2026-07-20 10:00:00');
    $other = donorOverviewUser();
    donorOverviewDonation($other, '2026-09-20 10:00:00');
    DonationAttempt::factory()->create([
        'donor_id' => $user->donor()->firstOrFail()->id,
        'status' => DonationAttemptStatus::DonorCancelled,
        'ended_at' => '2026-10-01 10:00:00',
    ]);
    $this->actingAs($user, 'donor');

    Livewire::test(Overview::class)
        ->assertSee($user->donorAccount->id)
        ->assertSeeTextInOrder(['Total donations', '1', 'First donation', 'Jul 20, 2026', 'Last donation', 'Jul 20, 2026'])
        ->assertDontSee($other->donorAccount->id)
        ->assertDontSee('Sep 20, 2026')
        ->assertDontSee('Oct 1, 2026')
        ->assertDontSee('OverviewPrivateStaffNoteSentinel')
        ->call('$refresh')
        ->assertSee($user->donorAccount->id)
        ->assertDontSee($other->donorAccount->id)
        ->assertDontSee('OverviewPrivateStaffNoteSentinel');

    Livewire::test(DonorDonationSummary::class)
        ->call('$refresh')
        ->assertSeeTextInOrder(['Total donations', '1', 'First donation', 'Jul 20, 2026', 'Last donation', 'Jul 20, 2026'])
        ->assertDontSee('Sep 20, 2026')
        ->assertDontSee('Oct 1, 2026')
        ->assertDontSee('OverviewPrivateStaffNoteSentinel');
});
