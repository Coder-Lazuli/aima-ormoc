<?php

use App\Enums\DonationAttemptStatus;
use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Filament\Donor\Pages\AccountContacts;
use App\Filament\Donor\Pages\Auth\Login as DonorLogin;
use App\Filament\Donor\Pages\ReactivateAccount;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\BloodDriveWillingDonor;
use App\Models\ConsentedDonorLiveBarangayLoc;
use App\Models\ConsentedLivetrackingDonorAcc;
use App\Models\Contact;
use App\Models\DonationAttempt;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Support\DonationAttemptTestSupport as DonationFixtures;
use Tests\Support\DonorRequestTestSupport as RequestFixtures;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
});

it('requires the current password on every deactivation submission', function (?string $password, string $message): void {
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');
    session(['auth.password_confirmed_at' => time()]);

    Livewire::test(AccountContacts::class)
        ->callAction('deactivate-donor-access', ['current_password' => $password])
        ->assertHasActionErrors(['current_password' => $message])
        ->assertActionMounted('deactivate-donor-access')
        ->assertNotNotified()
        ->assertNoRedirect();

    expect($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Active)
        ->and(Audit::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
})->with([
    'missing password' => [null, 'The current password field is required.'],
    'incorrect password' => ['incorrect-password', 'The password is incorrect.'],
]);

it('limits failed deactivation passwords across modal reopenings and allows retry after the cooldown', function (): void {
    $this->freezeTime();
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');
    $page = Livewire::test(AccountContacts::class)->mountAction('deactivate-donor-access');

    foreach (range(1, 5) as $attempt) {
        $page->fillForm(['current_password' => 'incorrect-password'])
            ->callMountedAction()
            ->assertHasActionErrors(['current_password' => 'The password is incorrect.'])
            ->assertNotNotified()
            ->assertNoRedirect();
    }

    $page->unmountAction()
        ->mountAction('deactivate-donor-access')
        ->fillForm(['current_password' => 'password'])
        ->callMountedAction()
        ->assertHasActionErrors(['current_password' => 'Too many password attempts. Try again in 60 seconds.'])
        ->assertActionMounted('deactivate-donor-access')
        ->assertNotNotified()
        ->assertNoRedirect();

    expect($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Active)
        ->and(Audit::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);

    $this->travel(61)->seconds();

    $page->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Donor access deactivated')
        ->assertRedirect(ReactivateAccount::getUrl(panel: 'donor'));

    expect($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Deactivated)
        ->and(Audit::query()->count())->toBe(1);
});

it('verifies the donor guard password when another guard has a different user', function (): void {
    $user = RequestFixtures::donor('O');
    $other = User::factory()->create(['password' => bcrypt('other-password')]);
    $this->actingAs($user, 'donor');
    $this->actingAs($other, 'web');
    Auth::shouldUse('web');

    $page = Livewire::test(AccountContacts::class)
        ->callAction('deactivate-donor-access', ['current_password' => 'other-password'])
        ->assertHasActionErrors(['current_password' => 'The password is incorrect.'])
        ->assertNotNotified()
        ->assertNoRedirect();

    expect($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Active);

    $page->fillForm(['current_password' => 'password'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Donor access deactivated')
        ->assertRedirect(ReactivateAccount::getUrl(panel: 'donor'));

    expect($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Deactivated)
        ->and(Audit::query()->sole()->actor_id)->toBe($user->id);
});

it('preserves restrictions imposed while deactivation confirmation is open', function (string $restriction): void {
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');
    $page = Livewire::test(AccountContacts::class)->mountAction('deactivate-donor-access');

    if ($restriction === 'suspended') {
        DonorAccount::query()->whereKey($user->donorAccount->id)->update(['active_status' => DonorAccountStatus::Suspended]);
    } else {
        $user->profile()->update(['block_status' => ProfileBlockStatus::Blocked]);
    }

    $page->fillForm(['current_password' => 'password'])
        ->callMountedAction()
        ->assertNotified('Could not deactivate')
        ->assertNoRedirect();

    expect($user->donorAccount->fresh()->active_status)->toBe(
        $restriction === 'suspended' ? DonorAccountStatus::Suspended : DonorAccountStatus::Active,
    )->and(Audit::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
})->with(['suspended', 'blocked']);

it('lets a signed-out deactivated donor authenticate and reach explicit reactivation', function (): void {
    $user = RequestFixtures::donor('O');
    $user->donorAccount->update(['active_status' => DonorAccountStatus::Deactivated]);
    $contact = Contact::query()->create([
        'contact' => 'returning-donor@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'user_claimed_at' => now(),
        'verified_at' => now(),
        'created_at' => now(),
    ]);

    Livewire::test(DonorLogin::class)
        ->set('loginChallengeDeviceId', 'feed-device-'.$user->id)
        ->fillForm(['email' => $contact->contact, 'password' => 'password'])
        ->call('authenticate')
        ->assertHasNoFormErrors()
        ->assertRedirect(Filament::getUrl());

    $this->assertAuthenticatedAs($user, 'donor');
    expect($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Deactivated);
    $this->withCookie('device_id', 'feed-device-'.$user->id)
        ->get(Filament::getUrl())
        ->assertRedirect(ReactivateAccount::getUrl(panel: 'donor'));
});

it('keeps access active when the record changes after deactivation confirmation opens', function (): void {
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');
    $page = Livewire::test(AccountContacts::class)->mountAction('deactivate-donor-access');
    DonorAccount::query()->whereKey($user->donorAccount->id)->increment('version');
    $user->unsetRelation('donorAccount');

    $page->fillForm(['current_password' => 'password'])
        ->callMountedAction()
        ->assertNotified('Could not deactivate')
        ->assertNoRedirect();

    expect($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Active)
        ->and(Audit::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

it('reports a suspension that arrives after the reactivation gate opens without restoring access', function (): void {
    $user = RequestFixtures::donor('O');
    $user->donorAccount->update(['active_status' => DonorAccountStatus::Deactivated]);
    $this->actingAs($user, 'donor');
    $page = Livewire::test(ReactivateAccount::class);
    DonorAccount::query()->whereKey($user->donorAccount->id)->update(['active_status' => DonorAccountStatus::Suspended]);

    $page->call('reactivate')
        ->assertNotified('Could not reactivate')
        ->assertRedirect(Filament::getUrl());

    expect($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Suspended)
        ->and(Audit::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

it('returns through the access gates when another request already changed the donor status', function (DonorAccountStatus $status): void {
    $user = RequestFixtures::donor('O');
    $user->donorAccount->update(['active_status' => DonorAccountStatus::Deactivated]);
    $this->actingAs($user, 'donor');
    $page = Livewire::test(ReactivateAccount::class);
    DonorAccount::query()->whereKey($user->donorAccount->id)->update(['active_status' => $status]);
    $user->unsetRelation('donorAccount');

    $page->call('reactivate')
        ->assertRedirect(Filament::getUrl())
        ->assertNotNotified();

    expect($user->donorAccount->fresh()->active_status)->toBe($status)
        ->and(Audit::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
})->with([DonorAccountStatus::Active, DonorAccountStatus::Suspended]);

it('explains deactivation once and keeps access unchanged when confirmation is cancelled', function (): void {
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');

    $page = Livewire::test(AccountContacts::class)
        ->assertSee('Pause your donor app access and notifications. Blood banks keep your donation records, and you can reactivate later.')
        ->assertDontSee('Deactivating signs you out')
        ->mountAction('deactivate-donor-access')
        ->assertActionMounted('deactivate-donor-access');

    $schemaName = $page->instance()->getMountedActionSchemaName();
    $document = new DOMDocument;
    @$document->loadHTML($page->instance()->{$schemaName}->toHtml());
    $xpath = new DOMXPath($document);
    $consequences = $xpath->query('//ul/li');

    expect(collect($consequences)->map(fn (DOMNode $item): string => trim($item->textContent))->all())
        ->toBe([
            'You stop receiving donor notifications, matching to blood requests, and counting toward blood-drive donor totals.',
            'Blood banks keep your donation records and may still contact you directly.',
            'Your location-sharing consent and any staff or administrator access stay unchanged.',
            'You can still visit a blood bank to donate; staff will assess your eligibility.',
            'To return after signing out, sign in and choose Reactivate donor access.',
        ]);

    $page->fillForm(['current_password' => 'password'])
        ->unmountAction()
        ->assertSet('mountedActions', [])
        ->mountAction('deactivate-donor-access')
        ->assertSchemaStateSet(['current_password' => null])
        ->unmountAction()
        ->assertNotNotified()
        ->assertNoRedirect();

    expect($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Active)
        ->and(Audit::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

it('offers reactivation and a protected sign-out form in the gate content', function (): void {
    $user = RequestFixtures::donor('O');
    $user->donorAccount->update(['active_status' => DonorAccountStatus::Deactivated]);
    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id);

    $response = $this->get(ReactivateAccount::getUrl(panel: 'donor'))
        ->assertSee('Donor access is deactivated')
        ->assertSee('Reactivate donor access')
        ->assertDontSee('sign out from the menu above');
    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $xpath = new DOMXPath($document);
    $forms = $xpath->query('//main[@id="fi-main-content"]//form');

    expect($forms->length)->toBe(1);
    $form = $forms->item(0);
    expect(strtoupper($form->getAttribute('method')))->toBe('POST')
        ->and($form->getAttribute('action'))->toBe(route('filament.donor.auth.logout'))
        ->and($xpath->query('.//input[@name="_token"]', $form)->length)->toBe(1)
        ->and(trim($xpath->query('.//button[@type="submit"]', $form)->item(0)->textContent))->toBe('Sign out');

    $this->post($form->getAttribute('action'))->assertRedirect();
    $this->assertGuest('donor');
    expect($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Deactivated);
});

it('preserves other roles and donor records through self-deactivation and reactivation without notifying the donor', function (): void {
    $user = RequestFixtures::donor('O');
    $administrator = AppAdminAccount::query()->create(['user_id' => $user->id, 'suspended' => false]);
    $staff = DonationFixtures::staff($user, DonationFixtures::facility('Donor access role preservation bank'));
    $consent = ConsentedLivetrackingDonorAcc::query()->create([
        'donor_acc_id' => $user->donorAccount->id,
        'consented_at' => now(),
    ]);
    $willingness = BloodDriveWillingDonor::factory()->create(['donor_acc_id' => $user->donorAccount->id]);
    $donor = $user->donorAccount->donor;
    $location = ConsentedDonorLiveBarangayLoc::query()->create([
        'consented_donor_acc_id' => $consent->id,
        'live_barangay_id' => $user->profile->barangay_id,
    ]);
    $donation = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => $staff->bsf_verified_id,
        'created_by' => $staff->id,
        'updated_by' => $staff->id,
        'status' => DonationAttemptStatus::Donated,
        'ended_at' => now(),
    ]);
    $retained = collect([$donor, $consent, $location, $willingness, $donation, $administrator, $staff])
        ->map(fn ($record): array => $record->fresh()->getAttributes());
    $originalPassword = $user->getAuthPassword();
    $this->actingAs($user, 'donor');

    Livewire::test(AccountContacts::class)
        ->callAction('deactivate-donor-access', ['current_password' => 'password'])
        ->assertHasNoActionErrors()
        ->assertSet('mountedActions', [])
        ->assertNotified('Donor access deactivated')
        ->assertRedirect(ReactivateAccount::getUrl(panel: 'donor'));

    expect($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Deactivated);
    foreach ([$donor, $consent, $location, $willingness, $donation, $administrator, $staff] as $index => $record) {
        expect($record->fresh()->getAttributes())->toEqual($retained[$index]);
    }
    expect($user->fresh()->getAuthPassword())->toBe($originalPassword);
    $audit = Audit::query()->sole();
    expect($audit->actor_id)->toBe($user->id)
        ->and($audit->action->code)->toBe('DONOR_ACCOUNT_DEACTIVATED')
        ->and($audit->details)->toEqual([
            'donor_account_id' => $user->donorAccount->id,
            'from' => 'ACTIVE',
            'to' => 'DEACTIVATED',
        ])
        ->and(Notification::query()->count())->toBe(0);
    $this->assertAuthenticatedAs($user, 'donor');
    $user->unsetRelation('donorAccount');

    Livewire::test(ReactivateAccount::class)
        ->call('reactivate')
        ->assertNotified('Donor access reactivated')
        ->assertRedirect(Filament::getUrl());

    expect($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Active)
        ->and($administrator->fresh()->suspended)->toBeFalse()
        ->and($staff->fresh()->suspended)->toBeFalse()
        ->and(Audit::query()->where('actor_id', $user->id)->whereHas('action', fn ($query) => $query->whereIn('code', ['DONOR_ACCOUNT_DEACTIVATED', 'DONOR_ACCOUNT_REACTIVATED']))->count())->toBe(2)
        ->and(Notification::query()->count())->toBe(0);
    $this->assertModelExists($donor);
    $this->assertModelExists($consent);
    $this->assertModelExists($willingness);
});
