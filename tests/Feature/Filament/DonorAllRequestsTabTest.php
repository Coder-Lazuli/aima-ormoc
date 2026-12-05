<?php

use App\Enums\BloodRequestStatus;
use App\Filament\Donor\Resources\OpenRequests\OpenRequestResource;
use App\Filament\Donor\Resources\OpenRequests\Pages\ListOpenRequests;
use App\Models\BloodRequest;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    (new AuditActionTypeSeeder)->run();
    T::seedReferenceData();
});

function allTabDonor(?string $type = 'O', ?string $rh = 'POSITIVE'): User
{
    $user = User::factory()->create([
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
        'require_pw_change' => false,
        'termsconditions_consented' => true,
    ]);
    DonorAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'active_status' => 'ACTIVE',
        'created_by' => $user->id,
        'updated_by' => $user->id,
    ]);
    Donor::factory()->create(['profile_id' => $user->profile_id, 'blood_type' => $type, 'rh_factor' => $rh]);

    return $user;
}

function allTabRequest(string $type = 'O', string $rh = 'POSITIVE', string $status = 'PENDING', int $minutesAgo = 0): BloodRequest
{
    static $sequence = 0;
    $sequence++;

    $facility = T::facility("All Tab Bank {$sequence}");
    $staff = T::staff(T::user(T::profile('AllTab', "Staff{$sequence}")), $facility, 'ADMINISTRATOR');
    $request = T::request($facility, $staff, bloodType: $type, rhFactor: $rh, published: true);
    T::requestUnit($request, 'WHOLE_BLOOD', 'PENDING');
    $request->forceFill([
        'status' => $status,
        'requested_at' => now()->subMinutes($minutesAgo),
    ])->saveQuietly();

    return $request;
}

it('defaults to the compatibility-scoped For you list', function (): void {
    $user = allTabDonor();
    $mine = allTabRequest();
    $other = allTabRequest(type: 'A');
    $this->actingAs($user, 'donor');

    $mineUrl = OpenRequestResource::getUrl('view', ['record' => $mine], panel: 'donor');

    Livewire::test(ListOpenRequests::class)
        ->assertSee($mineUrl)
        ->assertDontSee($other->getKey());
});

it('lists every published request on the All requests tab', function (): void {
    $user = allTabDonor();
    $mine = allTabRequest();
    $other = allTabRequest(type: 'A');
    $done = allTabRequest(type: 'B', status: BloodRequestStatus::Done->value);
    $this->actingAs($user, 'donor');

    Livewire::test(ListOpenRequests::class)
        ->set('requestTab', 'all')
        ->assertSee($other->getKey())
        ->assertSee($done->getKey())
        ->assertSee($mine->getKey());
});

it('links an out-of-type All card to the public aggregate page', function (): void {
    $user = allTabDonor();
    $other = allTabRequest(type: 'A');
    $this->actingAs($user, 'donor');

    Livewire::test(ListOpenRequests::class)
        ->set('requestTab', 'all')
        ->assertSee(route('requests.progress', ['reference' => $other->getKey()]));
});

it('shows an All requests empty state when there are no published requests', function (): void {
    $user = allTabDonor();
    $this->actingAs($user, 'donor');

    Livewire::test(ListOpenRequests::class)
        ->set('requestTab', 'all')
        ->assertSee('No requests to show');
});

it('returns to the first page when switching to All requests', function (): void {
    $user = allTabDonor();
    for ($i = 0; $i < 11; $i++) {
        allTabRequest(minutesAgo: $i);
    }
    allTabRequest(type: 'A', minutesAgo: 500);
    $this->actingAs($user, 'donor');

    Livewire::withQueryParams(['page' => 2])
        ->test(ListOpenRequests::class)
        ->set('requestTab', 'all')
        ->assertSet('paginators.page', 1)
        ->assertSee('All requests');
});

it('keeps the selected tab in the query string', function (): void {
    $user = allTabDonor();
    allTabRequest(type: 'A');
    $this->actingAs($user, 'donor');

    Livewire::withQueryParams(['requests-tab' => 'all'])
        ->test(ListOpenRequests::class)
        ->assertSee('A');
});
