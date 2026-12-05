<?php

use App\Enums\BloodUnitAction;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Filament\Donor\Pages\DonorProfile\History;
use App\Filament\Donor\Pages\Home;
use App\Filament\Donor\Resources\DonationVisits\DonationVisitResource;
use App\Filament\Donor\Resources\DonationVisits\Pages\ViewDonationVisit;
use App\Models\BloodDrive;
use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Services\Donors\DonorSelfServiceRead;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

function donationHistoryUser(): User
{
    $user = User::factory()->create();
    Donor::factory()->create(['profile_id' => $user->profile_id]);

    return $user;
}

function donationHistoryAttempt(User $user, array $attributes = []): DonationAttempt
{
    return DonationAttempt::factory()->create([
        'donor_id' => $user->donor()->firstOrFail()->id,
        'status' => DonationAttemptStatus::Donated,
        'started_at' => '2026-10-01 09:00:00',
        'ended_at' => '2026-10-01 10:15:00',
        ...$attributes,
    ]);
}

function donationHistorySignIn(User $user): void
{
    $user->update(['termsconditions_consented' => true, 'require_pw_change' => false]);
    DonorAccount::factory()->create(['user_id' => $user->id]);
    UserTrustedDevice::query()->create([
        'user_id' => $user->id,
        'device_id' => 'history-device-'.$user->id,
        'platform' => 'WEB',
        'trusted_at' => now(),
    ]);
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    test()->actingAs($user, 'donor')->withCookie('device_id', 'history-device-'.$user->id);
}

function donationHistorySnapshot(string $html, string $class): string
{
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
    foreach ($matches[1] as $encoded) {
        $snapshot = html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (json_decode($snapshot, true)['memo']['name'] === $class) {
            return $snapshot;
        }
    }

    throw new LogicException('The donation history page did not render the requested signed snapshot.');
}

/**
 * Legacy sparse rows cannot satisfy today's NOT NULL and foreign keys. A
 * connection-local temporary table exercises real reads without changing the
 * permanent schema, disabling constraints, or mocking the read service.
 *
 * @param  list<DonationAttempt>  $attempts
 */
function donationHistoryWithLegacyAttempts(array $attempts, Closure $assertions): void
{
    Schema::create('donation_attempts', function (Blueprint $table): void {
        $table->temporary();
        $table->unsignedBigInteger('id')->primary();
        $table->unsignedBigInteger('donor_id');
        $table->string('status');
        // The reader selects the visit's blood type for the donor API; the permanent table has both columns.
        $table->string('blood_type')->nullable();
        $table->string('rh_factor')->nullable();
        $table->unsignedBigInteger('blood_bank_id')->nullable();
        $table->unsignedBigInteger('from_blood_drive_id')->nullable();
        $table->dateTime('started_at')->nullable();
        $table->dateTime('ended_at')->nullable();
    });

    try {
        foreach ($attempts as $attempt) {
            DB::table('donation_attempts')->insert(array_intersect_key($attempt->getAttributes(), array_flip([
                'id', 'donor_id', 'status', 'blood_bank_id', 'from_blood_drive_id', 'started_at', 'ended_at',
            ])));
        }
        $assertions();
    } finally {
        DB::statement('DROP TEMPORARY TABLE donation_attempts');
    }
}

it('enforces donor account gates on history and detail loads and signed refreshes', function (string $gate, string $route, string $surface): void {
    $this->freezeTime();
    $user = donationHistoryUser();
    $facility = BsfVerified::factory()->create(['display_name' => 'ProtectedHistoryVisitSentinel']);
    $attempt = donationHistoryAttempt($user, ['blood_bank_id' => $facility->id]);
    donationHistorySignIn($user);
    $pageClass = $surface === 'history' ? History::class : ViewDonationVisit::class;
    $url = $surface === 'history' ? History::getUrl(panel: 'donor') : DonationVisitResource::getUrl('view', ['record' => $attempt->id], panel: 'donor');
    $snapshot = donationHistorySnapshot($this->get($url)->assertOk()->getContent(), $pageClass);
    match ($gate) {
        'terms' => $user->update(['termsconditions_consented' => false]),
        'password' => $user->update(['require_pw_change' => true]),
        'deactivated' => $user->donorAccount()->update(['active_status' => 'DEACTIVATED']),
        'suspended' => $user->donorAccount()->update(['active_status' => 'SUSPENDED']),
        'device' => UserTrustedDevice::query()->where('user_id', $user->id)->delete(),
    };
    $this->travel(6)->minutes();
    $this->actingAs($user->fresh(), 'donor');

    $this->withCredentials()->postJson(app('livewire')->getUpdateUri(), [
        'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => '$refresh', 'params' => [], 'path' => '']]]],
    ], ['X-Livewire' => 'true'])
        ->assertRedirect(route($route))->assertDontSee('ProtectedHistoryVisitSentinel');
    $this->actingAs($user->fresh(), 'donor')->get($url)
        ->assertRedirect(route($route))->assertDontSee('ProtectedHistoryVisitSentinel');
})->with([
    'terms' => ['terms', 'filament.donor.pages.accept-terms'],
    'password' => ['password', 'filament.donor.auth.profile'],
    'deactivated' => ['deactivated', 'filament.donor.pages.reactivate-account'],
    'suspended' => ['suspended', 'filament.donor.auth.login'],
    'device' => ['device', 'filament.donor.auth.login'],
])->with(['history', 'detail']);

it('requires authentication for history and detail loads and signed refreshes', function (string $surface): void {
    $user = donationHistoryUser();
    $facility = BsfVerified::factory()->create(['display_name' => 'ProtectedAnonymousVisitSentinel']);
    $attempt = donationHistoryAttempt($user, ['blood_bank_id' => $facility->id]);
    donationHistorySignIn($user);
    $pageClass = $surface === 'history' ? History::class : ViewDonationVisit::class;
    $url = $surface === 'history' ? History::getUrl(panel: 'donor') : DonationVisitResource::getUrl('view', ['record' => $attempt->id], panel: 'donor');
    $snapshot = donationHistorySnapshot($this->get($url)->assertOk()->getContent(), $pageClass);
    auth('donor')->logout();

    $this->get($url)->assertRedirect(route('filament.donor.auth.login'))->assertDontSee('ProtectedAnonymousVisitSentinel');
    $this->withCredentials()->postJson(app('livewire')->getUpdateUri(), [
        'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => '$refresh', 'params' => [], 'path' => '']]]],
    ], ['X-Livewire' => 'true'])->assertUnauthorized()->assertDontSee('ProtectedAnonymousVisitSentinel');
})->with(['history', 'detail']);

it('renders history timelines as ordered descriptions and times with native disclosure controls', function (): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user);
    foreach ([DonationAction::Applied, DonationAction::Donated] as $index => $action) {
        DonationAttemptTimeline::query()->create([
            'donation_attempt_id' => $attempt->id,
            'action' => $action,
            'recorded_by' => $attempt->created_by,
            'occured_at' => $index === 0 ? '2026-10-01 09:00:00' : '2026-10-01 10:15:00',
        ]);
    }
    donationHistorySignIn($user);

    $response = $this->get(History::getUrl(panel: 'donor'))->assertOk();
    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $xpath = new DOMXPath($document);
    $timeline = $xpath->query('//ol[@aria-label="Visit timeline"]/li');
    expect($timeline)->toHaveCount(2);
    expect(trim($timeline->item(0)->textContent))->toContain('Applied', 'Oct 1, 2026 9:00 AM');
    expect(trim($timeline->item(1)->textContent))->toContain('Donated', 'Oct 1, 2026 10:15 AM');
    $toggle = $xpath->query('//ol[@aria-label="Visit timeline"]/ancestor::section[1]//button[contains(@class, "fi-section-collapse-btn")]')->item(0);
    expect($toggle)->not->toBeNull();
    expect($toggle->getAttribute('type'))->toBe('button');
    expect($toggle->getAttribute('aria-expanded'))->toBe('false');
    expect($toggle->getAttribute('aria-label'))->not->toBe('');
});

it('shows the visit timeline on the detail page by description and time only', function (): void {
    $user = donationHistoryUser();
    $facility = BsfVerified::factory()->create(['display_name' => 'Detail Facility']);
    $attempt = donationHistoryAttempt($user, ['blood_bank_id' => $facility->id]);
    foreach ([DonationAction::Donated, DonationAction::Applied] as $index => $action) {
        DonationAttemptTimeline::query()->create([
            'donation_attempt_id' => $attempt->id,
            'action' => $action,
            'recorded_by' => $attempt->created_by,
            'occured_at' => $index === 0 ? '2026-10-01 10:15:00' : '2026-10-01 09:00:00',
        ]);
    }
    donationHistorySignIn($user);

    $response = $this->get(DonationVisitResource::getUrl('view', ['record' => $attempt->id], panel: 'donor'))
        ->assertOk()
        ->assertSee('Oct 1, 2026')
        ->assertSee('Detail Facility')
        ->assertSee('Facility visit')
        ->assertSee('9:00 AM')
        ->assertSee('Oct 1, 2026 10:15 AM')
        ->assertSee('1h 15m')
        ->assertSee('x-tooltip', false)
        ->assertSee('Clinical results and what happened to your blood are not shown here');

    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $timeline = (new DOMXPath($document))->query('//ol[@aria-label="Visit timeline"]/li');
    expect($timeline)->toHaveCount(2);
    expect(trim($timeline->item(0)->textContent))->toContain('Applied', 'Oct 1, 2026 9:00 AM');
    expect(trim($timeline->item(1)->textContent))->toContain('Donated', 'Oct 1, 2026 10:15 AM');
});

it('links an ended history visit to its resource detail page', function (): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user);
    donationHistorySignIn($user);

    Livewire::test(History::class)
        ->assertSee(DonationVisitResource::getUrl('view', ['record' => $attempt->id], panel: 'donor'), false);
});

it('returns not found for another donors visit and ignores a tampered donor id', function (string $scenario): void {
    $user = donationHistoryUser();
    $foreign = donationHistoryUser();
    $attempt = donationHistoryAttempt($scenario === 'own' ? $user : $foreign, [
        'ended_at' => $scenario === 'foreign open' ? null : '2026-10-01 10:15:00',
    ]);
    donationHistorySignIn($user);
    $url = DonationVisitResource::getUrl('view', ['record' => $scenario === 'missing' ? 999999999 : $attempt->id], panel: 'donor');

    $response = $this->get($url.'?donor_id='.$foreign->donor()->firstOrFail()->id);

    if ($scenario === 'own') {
        $response->assertOk()->assertSee('Donation visit');
    } else {
        $response->assertNotFound();
    }
})->with(['foreign ended', 'foreign open', 'missing', 'own']);

it('points to home while a visit is in progress and redirects the open visit detail', function (): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user, ['status' => DonationAttemptStatus::WaitingInterview, 'ended_at' => null]);
    donationHistorySignIn($user);
    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        $this->get(DonationVisitResource::getUrl('view', ['record' => $attempt->id], panel: 'donor'))
            ->assertRedirect(Home::getUrl(panel: 'donor'));
        $queries = implode('\n', array_column($connection->getQueryLog(), 'query'));
    } finally {
        $connection->disableQueryLog();
    }

    expect($queries)->not->toContain('donation_attempt_timeline');
    Livewire::test(History::class)->assertSee('Visit in progress')->assertSee(Home::getUrl(panel: 'donor'), false);
});

it('rechecks visit ownership and lifecycle on subsequent detail requests', function (string $change): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user);
    donationHistorySignIn($user);
    $response = $this->get(DonationVisitResource::getUrl('view', ['record' => $attempt->id], panel: 'donor'))->assertOk();
    $snapshot = donationHistorySnapshot($response->getContent(), ViewDonationVisit::class);

    $attempt->update($change === 'ownership'
        ? ['donor_id' => donationHistoryUser()->donor()->firstOrFail()->id]
        : ['ended_at' => null]);

    $response = $this->withCredentials()->postJson(app('livewire')->getUpdateUri(), [
        'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => '$refresh', 'params' => [], 'path' => '']]]],
    ], ['X-Livewire' => 'true']);

    if ($change === 'ownership') {
        $response->assertNotFound();
    } else {
        $response->assertOk()->assertJsonPath('components.0.effects.redirect', Home::getUrl(panel: 'donor'));
    }
})->with(['ownership', 'lifecycle']);

it('never exposes clinical or unit data on the list or the detail page', function (): void {
    $user = donationHistoryUser();
    $unit = BloodUnit::factory()->create(['hiv_ag_ab' => true]);
    $attempt = donationHistoryAttempt($user, [
        'collected_blood_id' => $unit->serial_number,
        'outcome_notes' => 'PrivateDetailOutcomeSentinel',
        'blood_pressure_mmhg' => 'PrivateDetailVitalsSentinel',
    ]);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Donated,
        'recorded_by' => $attempt->created_by,
        'occured_at' => '2026-10-01 10:15:00',
        'details' => ['reason' => 'PrivateDetailTimelineSentinel'],
    ]);
    // B76: a facility's reveal of the screening markers is its own log, so its reason never reaches the donor either.
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::ScreeningRevealed,
        'recorded_by' => $attempt->created_by,
        'occured_at' => '2026-10-01 11:00:00',
        'details' => ['reason' => 'PrivateDetailRevealSentinel'],
    ]);
    BloodUnitTimeline::query()->create([
        'blood_id' => $unit->serial_number,
        'action' => BloodUnitAction::FailedScreening,
        'description' => 'PrivateDetailUnitSentinel',
        'notes' => 'PrivateDetailDiscardSentinel',
        'bsf_verified_id_at_time' => $unit->kept_by_verified_bsf,
        'recorded_by' => $unit->added_by,
        'occured_at' => now(),
    ]);
    donationHistorySignIn($user);
    $private = [$unit->serial_number, 'PrivateDetailOutcomeSentinel', 'PrivateDetailVitalsSentinel', 'PrivateDetailTimelineSentinel', 'PrivateDetailUnitSentinel', 'PrivateDetailDiscardSentinel', 'PrivateDetailRevealSentinel', 'Screening result revealed'];
    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        foreach ([History::class, ViewDonationVisit::class] as $pageClass) {
            $url = $pageClass === History::class ? History::getUrl(panel: 'donor') : DonationVisitResource::getUrl('view', ['record' => $attempt->id], panel: 'donor');
            $response = $this->get($url)->assertOk();
            foreach ($private as $sentinel) {
                $response->assertDontSee($sentinel);
            }

            $page = Livewire::test($pageClass, $pageClass === History::class ? [] : ['record' => $attempt->id]);
            foreach ($private as $sentinel) {
                expect($page->html(false))->not->toContain($sentinel);
            }
            $page->call('$refresh');
            foreach ($private as $sentinel) {
                expect(json_encode([$page->snapshot, $page->effects]))->not->toContain($sentinel);
            }
        }
        $attemptQueries = array_filter(array_column($connection->getQueryLog(), 'query'), fn (string $query): bool => str_starts_with($query, 'select') && str_contains($query, 'donation_attempts'));
        foreach ($attemptQueries as $query) {
            expect($query)->not->toContain('select *', 'outcome_notes', 'blood_pressure_mmhg', 'collected_blood_id');
        }
    } finally {
        $connection->disableQueryLog();
    }
});

it('shows a generic deferral with no reason and no eligibility link', function (): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user, ['status' => DonationAttemptStatus::Deferred, 'outcome_notes' => 'PrivateDeferralReasonSentinel']);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Deferred,
        'details' => ['reason' => 'PrivateDeferralReasonSentinel'],
        'recorded_by' => $attempt->created_by,
        'occured_at' => '2026-10-01 10:15:00',
    ]);
    donationHistorySignIn($user);

    Livewire::test(ViewDonationVisit::class, ['record' => $attempt->id])
        ->assertSee('Deferred')
        ->assertDontSee('View eligibility')
        ->assertDontSee('PrivateDeferralReasonSentinel');
});

it('shows a lifted deferral as both entries with no void wording', function (): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user, ['status' => DonationAttemptStatus::Deferred]);
    foreach ([DonationAction::Deferred, DonationAction::DeferralLifted] as $index => $action) {
        DonationAttemptTimeline::query()->create([
            'donation_attempt_id' => $attempt->id,
            'action' => $action,
            'details' => ['reason' => 'PrivateLiftDetailsSentinel'],
            'deferral_lift_reason' => 'PrivateLiftReasonSentinel',
            'deferral_timeline_voided_at' => '2026-10-02 09:00:00',
            'recorded_by' => $attempt->created_by,
            'occured_at' => $index === 0 ? '2026-10-01 10:15:00' : '2026-10-02 09:00:00',
        ]);
    }
    donationHistorySignIn($user);

    Livewire::test(ViewDonationVisit::class, ['record' => $attempt->id])
        ->assertSeeInOrder(['Deferred', 'Oct 1, 2026 10:15 AM', 'Deferral lifted', 'Oct 2, 2026 9:00 AM'])
        ->assertDontSee('voided')
        ->assertDontSee('PrivateLiftDetailsSentinel')
        ->assertDontSee('PrivateLiftReasonSentinel');
});

it('shows who cancelled without a reason', function (DonationAttemptStatus $status, DonationAction $action, string $label): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user, ['status' => $status, 'outcome_notes' => 'PrivateCancelReasonSentinel']);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => $action,
        'details' => ['reason' => 'PrivateCancelDetailsSentinel'],
        'recorded_by' => $attempt->created_by,
        'occured_at' => '2026-10-01 10:15:00',
    ]);
    donationHistorySignIn($user);

    Livewire::test(ViewDonationVisit::class, ['record' => $attempt->id])
        ->assertSee($label)
        ->assertDontSee('PrivateCancelReasonSentinel')
        ->assertDontSee('PrivateCancelDetailsSentinel')
        ->assertDontSee('View eligibility');
})->with([
    'donor' => [DonationAttemptStatus::DonorCancelled, DonationAction::DonorCancelled, 'Cancelled by donor'],
    'facility' => [DonationAttemptStatus::BloodBankCancelled, DonationAction::BloodBankCancelled, 'Cancelled by blood service facility'],
]);

it('explains an empty detail timeline without inventing visit updates', function (): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user);
    donationHistorySignIn($user);

    Livewire::test(ViewDonationVisit::class, ['record' => $attempt->id])
        ->assertSee('Donated')
        ->assertSee('No visit updates recorded.')
        ->assertDontSee('aria-label="Visit timeline"', false);
});

it('shows an explanatory empty timeline for a history visit with no entries', function (): void {
    $user = donationHistoryUser();
    donationHistoryAttempt($user);
    donationHistorySignIn($user);

    Livewire::test(History::class)
        ->assertSee('Donated')
        ->assertSee('No visit updates recorded.');
});

it('falls back to plain labels when the facility or drive is missing', function (?int $facilityId, ?int $driveId, string $source): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user);
    $attempt->forceFill(['blood_bank_id' => $facilityId, 'from_blood_drive_id' => $driveId]);
    donationHistorySignIn($user);

    donationHistoryWithLegacyAttempts([$attempt], function () use ($user, $attempt, $source): void {
        $visit = app(DonorSelfServiceRead::class)->visitFor($user, $attempt->id);
        expect($visit['site_name'])->toBe('Facility not recorded');
        expect($visit['source'])->toBe($source);

        foreach ([History::class, ViewDonationVisit::class] as $pageClass) {
            $page = Livewire::test($pageClass, $pageClass === History::class ? [] : ['record' => $attempt->id])
                ->assertSee('Facility not recorded')
                ->assertSee($source)
                ->assertDontSee('987654321')
                ->assertDontSee('987654322');
            $page->call('$refresh')->assertSee('Facility not recorded')->assertSee($source);
        }
    });
})->with([
    'null facility and no drive' => [null, null, 'Facility visit'],
    'missing facility and no drive' => [987654321, null, 'Facility visit'],
    'null facility and missing drive' => [null, 987654322, 'Blood drive'],
    'missing facility and missing drive' => [987654321, 987654322, 'Blood drive'],
]);

it('shows a missing start placeholder without duration and includes that visit only under all years', function (): void {
    $user = donationHistoryUser();
    $sparse = donationHistoryAttempt($user);
    $dated = donationHistoryAttempt($user, ['started_at' => '2025-12-31 23:30:00', 'ended_at' => '2026-01-01 00:30:00']);
    $sparse->forceFill(['started_at' => null]);
    donationHistorySignIn($user);

    donationHistoryWithLegacyAttempts([$sparse, $dated], function () use ($user, $sparse): void {
        $read = app(DonorSelfServiceRead::class);
        $visit = $read->visitFor($user, $sparse->id);
        expect($visit['started_at'])->toBe('Date not recorded');
        expect($visit['started_time'])->toBeNull();
        expect($visit['duration'])->toBeNull();
        expect($read->history($user)->total())->toBe(2);
        expect($read->historyYears($user))->toBe([2025]);
        expect($read->history($user, ['year' => '2025'])->getCollection()->pluck('started_at')->all())
            ->toBe(['Dec 31, 2025']);

        Livewire::test(History::class)
            ->assertSee('Date not recorded')
            ->set('year', '2025')
            ->assertDontSee('Date not recorded')
            ->assertSee('Dec 31, 2025');
        Livewire::test(ViewDonationVisit::class, ['record' => $sparse->id])
            ->assertSee('Date not recorded')
            ->assertSee('Time not recorded')
            ->assertSee('Donated')
            ->assertDontSee('Duration');
    });
});

it('renders the first-time empty state when there is no donor record and returns not found for detail ids', function (): void {
    $user = User::factory()->create();
    $foreign = donationHistoryAttempt(donationHistoryUser());
    donationHistorySignIn($user);

    $this->get(History::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('No donation visits yet.')
        ->assertSee('Staff record your visits at the facility.');
    $this->get(DonationVisitResource::getUrl('view', ['record' => $foreign->id], panel: 'donor'))
        ->assertNotFound();
});

it('ignores unknown filter values in the url while preserving the other valid filter on refresh', function (array $filters, string $outcome, string $year, string $shown, string $hidden): void {
    $user = donationHistoryUser();
    donationHistoryAttempt($user, ['started_at' => '2025-01-01 09:00:00']);
    donationHistoryAttempt($user, ['started_at' => '2026-02-02 09:00:00', 'status' => DonationAttemptStatus::Deferred]);
    donationHistorySignIn($user);

    $response = $this->get(History::getUrl(panel: 'donor').'?'.http_build_query($filters))
        ->assertOk()->assertSee($shown)->assertDontSee($hidden);
    $snapshot = donationHistorySnapshot($response->getContent(), History::class);
    expect(json_decode($snapshot, true)['data'])->toMatchArray(['outcome' => $outcome, 'year' => $year]);

    $update = $this->withCredentials()->postJson(app('livewire')->getUpdateUri(), [
        'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => '$refresh', 'params' => [], 'path' => '']]]],
    ], ['X-Livewire' => 'true'])->assertOk();
    expect(json_decode($update->json('components.0.snapshot'), true)['data'])
        ->toMatchArray(['outcome' => $outcome, 'year' => $year]);
    expect($update->json('components.0.effects.html'))->toContain($shown)->not->toContain($hidden);
})->with([
    'unknown outcome' => [['outcome' => '<script>UnknownOutcomeSentinel</script>', 'year' => '2025'], 'all', '2025', 'Jan 1, 2025', 'Feb 2, 2026'],
    'array outcome' => [['outcome' => ['donated'], 'year' => '2025'], 'all', '2025', 'Jan 1, 2025', 'Feb 2, 2026'],
    'unavailable year' => [['outcome' => 'deferred', 'year' => '9999'], 'deferred', '', 'Feb 2, 2026', 'Jan 1, 2025'],
    'malformed year' => [['outcome' => 'deferred', 'year' => '2025 OR 1=1'], 'deferred', '', 'Feb 2, 2026', 'Jan 1, 2025'],
    'array year' => [['outcome' => 'deferred', 'year' => ['2025']], 'deferred', '', 'Feb 2, 2026', 'Jan 1, 2025'],
]);

it('ignores a tampered donor id on history loads and subsequent requests', function (): void {
    $user = donationHistoryUser();
    $foreign = donationHistoryUser();
    donationHistoryAttempt($user);
    donationHistoryAttempt($foreign, ['started_at' => '2024-03-03 09:00:00']);
    donationHistorySignIn($user);

    $response = $this->get(History::getUrl(panel: 'donor').'?donor_id='.$foreign->donor()->firstOrFail()->id)
        ->assertOk()->assertSee('Oct 1, 2026')->assertDontSee('Mar 3, 2024');
    $snapshot = donationHistorySnapshot($response->getContent(), History::class);
    $update = $this->withCredentials()->postJson(app('livewire')->getUpdateUri().'?donor_id='.$foreign->donor()->firstOrFail()->id, [
        'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => '$refresh', 'params' => [], 'path' => '']]]],
    ], ['X-Livewire' => 'true'])->assertOk();
    expect($update->json('components.0.effects.html'))->toContain('Oct 1, 2026')->not->toContain('Mar 3, 2024');
});

it('escapes stored visit timeline descriptions on detail rendering', function (): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user);
    $entry = DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Donated,
        'recorded_by' => $attempt->created_by,
        'occured_at' => '2026-10-01 10:15:00',
    ]);
    $entry->forceFill(['description' => '<script>alert("HistoryXssSentinel")</script>'])->save();
    donationHistorySignIn($user);

    Livewire::test(ViewDonationVisit::class, ['record' => $attempt->id])
        ->assertSee('<script>alert("HistoryXssSentinel")</script>')
        ->assertDontSee('<script>alert("HistoryXssSentinel")</script>', false);
});

it('lists only own ended visits newest first without requiring filters', function (): void {
    $user = donationHistoryUser();
    donationHistoryAttempt($user, ['started_at' => '2026-09-01 09:00:00']);
    donationHistoryAttempt($user);
    donationHistoryAttempt($user, ['ended_at' => null]);
    donationHistoryAttempt(donationHistoryUser());

    $history = app(DonorSelfServiceRead::class)->history($user);

    expect($history->total())->toBe(2)
        ->and($history->perPage())->toBe(10)
        ->and($history->getCollection()->pluck('started_at')->all())->toBe(['Oct 1, 2026', 'Sep 1, 2026']);
});

it('filters ended visits by outcome including both cancellation statuses', function (string $outcome, array $expected): void {
    $user = donationHistoryUser();
    foreach ([DonationAttemptStatus::Donated, DonationAttemptStatus::Deferred, DonationAttemptStatus::DonorCancelled, DonationAttemptStatus::BloodBankCancelled] as $status) {
        donationHistoryAttempt($user, ['status' => $status]);
    }

    $history = app(DonorSelfServiceRead::class)->history($user, ['outcome' => $outcome]);

    expect($history->getCollection()->pluck('status_value')->all())->toBe($expected);
})->with([
    'all' => ['all', ['BLOOD_BANK_CANCELLED', 'DONOR_CANCELLED', 'DEFERRED', 'DONATED']],
    'donated' => ['donated', ['DONATED']],
    'deferred' => ['deferred', ['DEFERRED']],
    'cancelled' => ['cancelled', ['BLOOD_BANK_CANCELLED', 'DONOR_CANCELLED']],
]);

it('offers only distinct years from own ended start timestamps', function (): void {
    $user = donationHistoryUser();
    donationHistoryAttempt($user);
    donationHistoryAttempt($user, ['status' => DonationAttemptStatus::Deferred]);
    donationHistoryAttempt($user, ['started_at' => '2025-12-31 23:30:00', 'ended_at' => '2026-01-01 00:30:00']);
    donationHistoryAttempt($user, ['started_at' => '2024-01-01 09:00:00', 'ended_at' => null]);
    donationHistoryAttempt(donationHistoryUser(), ['started_at' => '2023-01-01 09:00:00']);

    expect(app(DonorSelfServiceRead::class)->historyYears($user))->toBe([2026, 2025]);
});

it('filters by available start year while normalizing each filter independently', function (array $filters, array $expected): void {
    $user = donationHistoryUser();
    donationHistoryAttempt($user);
    donationHistoryAttempt($user, ['status' => DonationAttemptStatus::Deferred]);
    donationHistoryAttempt($user, ['started_at' => '2025-12-31 23:30:00', 'ended_at' => '2026-01-01 00:30:00']);

    $history = app(DonorSelfServiceRead::class)->history($user, $filters);

    expect($history->getCollection()->map(fn (array $visit): array => [$visit['started_at'], $visit['status_value']])->all())->toBe($expected);
})->with([
    'integer and cross-year visit' => [['year' => 2025], [['Dec 31, 2025', 'DONATED']]],
    'URL year string' => [['year' => '2025'], [['Dec 31, 2025', 'DONATED']]],
    'combined filters' => [['year' => 2026, 'outcome' => 'donated'], [['Oct 1, 2026', 'DONATED']]],
    'valid unmatched combination' => [['year' => 2025, 'outcome' => 'deferred'], []],
    'unknown outcome preserves year' => [['year' => '2025', 'outcome' => 'nonsense'], [['Dec 31, 2025', 'DONATED']]],
    'array outcome preserves year' => [['year' => '2025', 'outcome' => ['donated']], [['Dec 31, 2025', 'DONATED']]],
    'unavailable year preserves outcome' => [['year' => '9999', 'outcome' => 'deferred'], [['Oct 1, 2026', 'DEFERRED']]],
    'array year preserves outcome' => [['year' => ['2025'], 'outcome' => 'deferred'], [['Oct 1, 2026', 'DEFERRED']]],
    'fractional year preserves outcome' => [['year' => 2025.5, 'outcome' => 'deferred'], [['Oct 1, 2026', 'DEFERRED']]],
    'SQL-shaped year preserves outcome' => [['year' => '2025 OR 1=1', 'outcome' => 'deferred'], [['Oct 1, 2026', 'DEFERRED']]],
    'boolean year preserves outcome' => [['year' => true, 'outcome' => 'deferred'], [['Oct 1, 2026', 'DEFERRED']]],
]);

it('projects safe visit facts and chronological stages without clinical fields', function (): void {
    $user = donationHistoryUser();
    $drive = BloodDrive::factory()->create(['venue_name' => 'PrivateDriveVenueSentinel']);
    $facility = BsfVerified::factory()->create(['display_name' => 'History Facility']);
    $attempt = donationHistoryAttempt($user, [
        'status' => DonationAttemptStatus::Deferred,
        'from_blood_drive_id' => $drive->id,
        'blood_bank_id' => $facility->id,
        'outcome_notes' => 'PrivateOutcomeSentinel',
        'blood_pressure_mmhg' => 'PrivateVitalsSentinel',
    ]);
    foreach ([DonationAction::DeferralLifted, DonationAction::Deferred] as $index => $action) {
        DonationAttemptTimeline::query()->create([
            'donation_attempt_id' => $attempt->id,
            'action' => $action,
            'details' => ['reason' => 'PrivateDetailsSentinel'],
            'deferral_lift_reason' => 'PrivateLiftReasonSentinel',
            'deferral_timeline_voided_at' => '2026-10-02 09:00:00',
            'recorded_by' => $attempt->created_by,
            'occured_at' => $index === 0 ? '2026-10-02 09:00:00' : '2026-10-01 10:15:00',
        ]);
    }

    $visit = app(DonorSelfServiceRead::class)->visitFor($user, $attempt->id);

    expect($visit)->toBe([
        'id' => $attempt->id,
        'started_at' => 'Oct 1, 2026',
        'started_time' => '9:00 AM',
        'ended_at' => 'Oct 1, 2026 10:15 AM',
        'status' => 'Deferred',
        'status_value' => 'DEFERRED',
        'status_color' => 'warning',
        'status_icon' => 'heroicon-o-pause-circle',
        'outcome' => 'deferred',
        'site_name' => 'History Facility',
        'source' => 'Blood drive',
        'duration' => '1h 15m',
        'timeline' => [
            ['action' => 'DEFERRED', 'description' => 'Deferred', 'occured_at' => 'Oct 1, 2026 10:15 AM'],
            ['action' => 'DEFERRAL_LIFTED', 'description' => 'Deferral lifted', 'occured_at' => 'Oct 2, 2026 9:00 AM'],
        ],
    ]);
    expect(app(DonorSelfServiceRead::class)->history($user)->items())->toBe([$visit]);
});

it('keeps single visit lookup scoped to own ended attempts', function (): void {
    $user = donationHistoryUser();
    $own = donationHistoryAttempt($user);
    $open = donationHistoryAttempt($user, ['ended_at' => null]);
    $foreign = donationHistoryAttempt(donationHistoryUser());
    $foreignOpen = donationHistoryAttempt(donationHistoryUser(), ['ended_at' => null]);
    $read = app(DonorSelfServiceRead::class);

    expect($read->visitFor($user, $own->id)['id'])->toBe($own->id);
    expect($read->visitFor($user, $open->id))->toBeNull();
    expect($read->visitFor($user, $foreign->id))->toBeNull();
    expect($read->visitFor($user, $foreignOpen->id))->toBeNull();
    expect($read->visitFor($user, 999999999))->toBeNull();
});

it('preserves the current visit projection with a nullable outcome and duration', function (): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user, ['status' => DonationAttemptStatus::WaitingInterview, 'ended_at' => null]);

    $visit = app(DonorSelfServiceRead::class)->currentVisit($user);

    expect($visit['id'])->toBe($attempt->id)
        ->and($visit['status'])->toBe('Waiting interview')
        ->and($visit['outcome'])->toBeNull()
        ->and($visit['ended_at'])->toBeNull()
        ->and($visit['duration'])->toBeNull()
        ->and($visit['source'])->toBe('Facility visit')
        ->and($visit['timeline'])->toBe([]);
});

it('paginates tied visits by descending id without duplicates', function (): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user);
    $ids = [$attempt->id];
    foreach (range(1, 10) as $index) {
        $ids[] = donationHistoryAttempt($user, [
            'blood_bank_id' => $attempt->blood_bank_id,
            'created_by' => $attempt->created_by,
            'updated_by' => $attempt->updated_by,
        ])->id;
    }
    $read = app(DonorSelfServiceRead::class);

    $first = $read->history($user);
    request()->merge(['page' => 2]);
    $second = $read->history($user);

    expect($first->total())->toBe(11)
        ->and($first->getCollection()->pluck('id')->all())->toBe(array_reverse(array_slice($ids, 1)))
        ->and($second->getCollection()->pluck('id')->all())->toBe([$attempt->id]);
});

it('returns empty history and scoped reads when there is no donor record', function (): void {
    $user = User::factory()->create();
    $foreign = donationHistoryAttempt(donationHistoryUser());
    $read = app(DonorSelfServiceRead::class);

    expect($read->history($user)->total())->toBe(0);
    expect($read->historyYears($user))->toBe([]);
    expect($read->visitFor($user, $foreign->id))->toBeNull();
    expect($read->currentVisit($user))->toBeNull();
});

it('never selects clinical fields or loads drive request and blood unit data', function (): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user, ['outcome_notes' => 'PrivateQueryOutcomeSentinel']);
    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        app(DonorSelfServiceRead::class)->history($user);
        app(DonorSelfServiceRead::class)->visitFor($user, $attempt->id);
        $queries = implode('\n', array_column($connection->getQueryLog(), 'query'));
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    expect($queries)->not->toContain(
        'outcome_notes', 'blood_pressure_mmhg', 'temperature_c', 'hemoglobin',
        'weight_kg', 'pulse_rate_bpm', 'details',
        'deferral_lift_reason', 'deferral_timeline_voided_at', 'blood_units',
        'blood_unit_timeline', 'blood_drives', 'blood_requests', 'request_id',
    );
});

it('provides a status icon that Filament can render', function (): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user, ['status' => DonationAttemptStatus::Deferred]);

    $visit = app(DonorSelfServiceRead::class)->visitFor($user, $attempt->id);

    expect(\Filament\Support\generate_icon_html($visit['status_icon'])->toHtml())->toContain('<svg');
});

it('formats visit duration in minutes and exact hours', function (string $endedAt, string $expected): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user, ['ended_at' => $endedAt]);

    $visit = app(DonorSelfServiceRead::class)->visitFor($user, $attempt->id);

    expect($visit['duration'])->toBe($expected);
})->with([
    'minutes' => ['2026-10-01 09:45:00', '45 min'],
    'exact hour' => ['2026-10-01 10:00:00', '1h'],
]);

it('filters the history by outcome and year from shareable URL state', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donationHistoryUser();
    donationHistoryAttempt($user, ['started_at' => '2025-01-01 09:00:00']);
    donationHistoryAttempt($user, ['started_at' => '2026-02-02 09:00:00']);
    donationHistoryAttempt($user, ['started_at' => '2025-03-03 09:00:00', 'status' => DonationAttemptStatus::Deferred]);
    donationHistoryAttempt(donationHistoryUser(), ['started_at' => '2023-01-01 09:00:00']);
    $this->actingAs($user, 'donor');

    $page = Livewire::withQueryParams(['outcome' => 'donated', 'year' => '2025'])
        ->test(History::class)
        ->assertSet('outcome', 'donated')
        ->assertSet('year', '2025')
        ->assertSee('Jan 1, 2025')
        ->assertDontSee('Feb 2, 2026')
        ->assertDontSee('Mar 3, 2025')
        ->assertSee('All years')
        ->assertSee('value="2025"', false)
        ->assertSee('value="2026"', false)
        ->assertDontSee('value="2023"', false);

    $document = new DOMDocument;
    @$document->loadHTML($page->html());
    expect((new DOMXPath($document))->query('//button[@aria-selected="true" and normalize-space(.)="Donated"]')->length)->toBe(1);
    expect((new DOMXPath($document))->query('//select[option[@value="2025"]]/ancestor::*[contains(@style, "--cols-default: repeat(2,") and contains(@style, "--cols-sm: repeat(4,")]')->length)->toBe(1);

    $page
        ->set('outcome', 'deferred')
        ->assertSee('Mar 3, 2025')
        ->assertDontSee('Jan 1, 2025')
        ->set('year', '')
        ->set('outcome', 'all')
        ->assertSee('Feb 2, 2026')
        ->assertSee('Jan 1, 2025');
});

it('returns to the first page when a history filter changes', function (string $filter, string $value): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user, ['started_at' => '2025-01-01 09:00:00']);
    foreach (range(1, 10) as $day) {
        donationHistoryAttempt($user, ['started_at' => sprintf('2026-02-%02d 09:00:00', $day), 'blood_bank_id' => $attempt->blood_bank_id]);
    }
    $this->actingAs($user, 'donor');

    Livewire::test(History::class)
        ->call('nextPage')
        ->assertSee('Jan 1, 2025')
        ->set($filter, $value)
        ->assertSet('paginators.page', 1)
        ->assertSee('Feb 10, 2026')
        ->assertDontSee('Jan 1, 2025');
})->with(['outcome' => ['outcome', 'donated'], 'year' => ['year', '2026']]);

it('preserves valid history filters on reload and resets URL pagination after a signed filter update', function (): void {
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user, ['started_at' => '2026-02-01 09:00:00']);
    foreach (range(2, 11) as $day) {
        donationHistoryAttempt($user, [
            'started_at' => sprintf('2026-02-%02d 09:00:00', $day),
            'blood_bank_id' => $attempt->blood_bank_id,
            'created_by' => $attempt->created_by,
            'updated_by' => $attempt->updated_by,
        ]);
    }
    donationHistoryAttempt($user, ['status' => DonationAttemptStatus::Deferred, 'started_at' => '2025-01-01 09:00:00']);
    donationHistorySignIn($user);
    $url = History::getUrl(panel: 'donor');
    $response = $this->get($url.'?outcome=donated&year=2026&page=2')
        ->assertOk()->assertSee('Feb 1, 2026')->assertDontSee('Feb 11, 2026');
    $snapshot = donationHistorySnapshot($response->getContent(), History::class);

    $update = $this->withCredentials()->postJson(app('livewire')->getUpdateUri(), [
        'components' => [['snapshot' => $snapshot, 'updates' => ['outcome' => 'deferred', 'year' => '2025'], 'calls' => []]],
    ], ['X-Livewire' => 'true'])->assertOk();
    $state = json_decode($update->json('components.0.snapshot'), true)['data'];
    expect($state)->toMatchArray(['outcome' => 'deferred', 'year' => '2025']);
    expect($state['paginators'][0]['page'])->toBe(1);
    expect($update->json('components.0.effects.html'))->toContain('Jan 1, 2025')->not->toContain('Feb 1, 2026');

    $reload = $this->get($url.'?outcome=deferred&year=2025')
        ->assertOk()->assertSee('Jan 1, 2025')->assertDontSee('Feb 1, 2026');
    expect(json_decode(donationHistorySnapshot($reload->getContent(), History::class), true)['data'])
        ->toMatchArray(['outcome' => 'deferred', 'year' => '2025']);
});

it('shows the filtered-empty state with a clear filters action', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donationHistoryUser();
    donationHistoryAttempt($user, ['started_at' => '2025-01-01 09:00:00']);
    donationHistoryAttempt($user, ['started_at' => '2026-02-02 09:00:00', 'status' => DonationAttemptStatus::Deferred]);
    $this->actingAs($user, 'donor');

    Livewire::withQueryParams(['outcome' => 'deferred', 'year' => '2025', 'page' => 2])
        ->test(History::class)
        ->assertSee('No visits match these filters')
        ->assertDontSee('No donation visits yet.')
        ->assertSee('Clear filters')
        ->callAction(TestAction::make('clearFilters')->schemaComponent('donation-history', schema: 'content'))
        ->assertSet('outcome', 'all')
        ->assertSet('year', '')
        ->assertSet('paginators.page', 1)
        ->assertRedirect(History::getUrl(panel: 'donor'));

    Livewire::withQueryParams([])->test(History::class)
        ->assertSee('Feb 2, 2026')
        ->assertSee('Jan 1, 2025')
        ->assertDontSee('No visits match these filters');
});

it('lists ended visits newest first with facility source duration and an outcome badge', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donationHistoryUser();
    $facility = BsfVerified::factory()->create(['display_name' => 'History Card Facility']);
    donationHistoryAttempt($user, ['blood_bank_id' => $facility->id, 'started_at' => '2026-09-01 09:00:00', 'status' => DonationAttemptStatus::Deferred]);
    donationHistoryAttempt($user, ['blood_bank_id' => $facility->id]);
    $this->actingAs($user, 'donor');

    $page = Livewire::test(History::class)
        ->assertSeeInOrder(['Oct 1, 2026', 'Sep 1, 2026'])
        ->assertSee('History Card Facility')
        ->assertSee('Facility visit')
        ->assertSee('1h 15m');

    $document = new DOMDocument;
    @$document->loadHTML($page->html());
    $badges = (new DOMXPath($document))->query('//*[contains(concat(" ", normalize-space(@class), " "), " fi-badge ")]');
    $labels = [];
    foreach ($badges as $badge) {
        $labels[] = trim($badge->textContent);
    }
    expect($labels)->toContain('Donated', 'Deferred');
});

it('shows the first-time empty state without an aggregate summary or ended visits', function (string $scenario): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = $scenario === 'no donor' ? User::factory()->create() : donationHistoryUser();
    if ($scenario === 'open visit') {
        donationHistoryAttempt($user, ['status' => DonationAttemptStatus::WaitingInterview, 'ended_at' => null]);
    }
    $this->actingAs($user, 'donor');

    $page = Livewire::test(History::class)
        ->assertDontSee('Donation summary')
        ->assertDontSee('Total donations')
        ->assertDontSee('No donations yet')
        ->assertSee('No donation visits yet.')
        ->assertSee('Staff record your visits at the facility.')
        ->assertDontSee('No visits match these filters');

    if ($scenario === 'open visit') {
        $page->assertSee('Visit in progress')
            ->assertSee(Home::getUrl(panel: 'donor'), false)
            ->assertDontSee('Oct 1, 2026');
    } else {
        $page->assertDontSee('Visit in progress');
    }
})->with(['no donor', 'no visits', 'open visit']);

it('normalizes each history URL filter independently while preserving the valid filter', function (array $filters, string $outcome, string $year, string $date): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donationHistoryUser();
    donationHistoryAttempt($user, ['started_at' => '2025-01-01 09:00:00']);
    donationHistoryAttempt($user, ['started_at' => '2026-02-02 09:00:00', 'status' => DonationAttemptStatus::Deferred]);
    $this->actingAs($user, 'donor');

    Livewire::withQueryParams($filters)
        ->test(History::class)
        ->assertSet('outcome', $outcome)
        ->assertSet('year', $year)
        ->assertSee($date);
})->with([
    'unknown outcome' => [['outcome' => 'unknown', 'year' => '2025'], 'all', '2025', 'Jan 1, 2025'],
    'array outcome' => [['outcome' => ['donated'], 'year' => '2025'], 'all', '2025', 'Jan 1, 2025'],
    'unavailable year' => [['outcome' => 'deferred', 'year' => '9999'], 'deferred', '', 'Feb 2, 2026'],
    'array year' => [['outcome' => 'deferred', 'year' => ['2025']], 'deferred', '', 'Feb 2, 2026'],
]);

it('keeps the aggregate summary off history while showing visit facts', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donationHistoryUser();
    $attempt = donationHistoryAttempt($user);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Donated,
        'recorded_by' => $attempt->created_by,
        'occured_at' => '2026-10-01 10:15:00',
    ]);
    $this->travelTo(now()->setDate(2026, 10, 20));
    $this->actingAs($user, 'donor');

    Livewire::test(History::class)
        ->assertDontSee('Donation summary')
        ->assertDontSee('Total donations')
        ->assertDontSee('First donation')
        ->assertDontSee('Last donation')
        ->assertDontSee('Return eligibility')
        ->assertSee('Oct 1, 2026')
        ->assertSee('Donated')
        ->assertSee('1h 15m');
});
