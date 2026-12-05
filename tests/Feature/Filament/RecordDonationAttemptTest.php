<?php

use App\Actions\RecordDonationAttemptAction;
use App\Enums\BsfStaffRole;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAttemptStatus;
use App\Enums\ProfileBlockStatus;
use App\Filament\Facility\Pages\RegisterAccount;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ListDonationAttempts;
use App\Filament\Facility\Resources\DonationAttempts\Pages\RecordDonationAttempt;
use App\Filament\Forms\Components\ComponentChoice;
use App\Models\Audit;
use App\Models\BloodDrive;
use App\Models\BloodRequest;
use App\Models\BsfStaffAccount;
use App\Models\Contact;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Models\Profile;
use App\Support\BarangayReference;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures;
use Tests\Support\DonationAttemptTestSupport as T;

/*
 * R1.1, R4.1, R4.5, R2.2, R2.3 — "Record donation attempt" is a wizard that
 * finds or adds the person and starts the attempt in one go; a donor record is
 * never made without the attempt.
 */

beforeEach(function (): void {
    $this->staffUser = T::user(T::profile('System', 'Staff'));
    $this->tenant = T::facility('Ormoc Blood Bank');
    T::staff($this->staffUser, $this->tenant, BsfStaffRole::Administrator->value);

    Auth::guard('facility')->login($this->staffUser);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($this->tenant);
});

/** The switches of a component choice with the given components on and the others off. */
function rdaTicks(array $on): array
{
    return collect(ComponentChoice::DEFAULT)->map(fn (bool $default, string $component): bool => in_array($component, $on, true))->all();
}

function rdaStaff(): BsfStaffAccount
{
    return Filament::auth()->user()->bsfStaffAccount;
}

/** A place from the barangay reference, as the address picker returns it. */
function rdaLocation(int $barangayIndex = 0): array
{
    $tree = BarangayReference::provinceTree('Leyte');
    $city = array_key_first($tree['barangays']);

    return ['province' => 'Leyte', 'city' => $city, 'barangay' => $tree['barangays'][$city][$barangayIndex]];
}

function rdaBarangayId(int $index = 0): int
{
    $place = rdaLocation($index);

    return BarangayReference::resolve($place['province'], $place['city'], $place['barangay'])->id;
}

/** Typed details of a person who is new to the system. */
function rdaTyped(array $overrides = []): array
{
    return array_merge([
        'last_name' => 'Newcomer',
        'first_name' => 'Nina',
        'middle_name' => '',
        'suffix' => null,
        'sex' => 'FEMALE',
        'birthdate' => '1995-05-05',
        'barangay_id' => rdaBarangayId(0),
        'email' => 'nina.newcomer@example.com',
    ], $overrides);
}

function rdaRun(array $data): DonationAttempt
{
    return app(RecordDonationAttemptAction::class)->handle(
        $data,
        Filament::auth()->user(),
        rdaStaff(),
        test()->tenant,
        'BLOOD_BANK_ADMINISTRATOR',
    );
}

function rdaAudit(string $code, int $subjectId): ?Audit
{
    return Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', $code))
        ->where('subject_id', $subjectId)
        ->latest('id')
        ->first();
}

// ---------------------------------------------------------------- the action

it('makes the profile, the donor, the contact and the attempt together for a new person (R1.1, R4.1, R4.5)', function (): void {
    $attempt = rdaRun(rdaTyped());

    $donor = Donor::query()->findOrFail($attempt->donor_id);

    expect($attempt->status)->toBe(DonationAttemptStatus::WaitingInterview)
        ->and($attempt->blood_bank_id)->toBe($this->tenant->getKey())
        ->and($attempt->request_id)->toBeNull()
        ->and($attempt->walkin_intended_bsf_id)->toBeNull()
        ->and($donor->profile->full_name)->toContain('NINA')
        ->and($donor->claimedContacts()->count())->toBe(1);
});

it('leaves no profile, donor or attempt behind when it refuses (R1.1, R4.1)', function (): void {
    $profiles = Profile::query()->count();

    expect(fn () => rdaRun(rdaTyped(['email' => null])))->toThrow(ValidationException::class);

    expect(Profile::query()->count())->toBe($profiles)
        ->and(Donor::query()->count())->toBe(0)
        ->and(DonationAttempt::query()->count())->toBe(0);
});

it('asks a new person for a phone number or an email (R4.5)', function (): void {
    expect(fn () => rdaRun(rdaTyped(['email' => null, 'phone' => null])))
        ->toThrow(ValidationException::class, 'email address or a phone number');
});

it('refuses a contact verified to another account, and accepts one only claimed (R1.2, R4.5)', function (): void {
    $owner = T::user(T::profile('Owner', 'Verified'));
    Contact::factory()->claimedBy($owner->id)->create(['contact' => 'taken@example.com', 'kind' => 'EMAIL', 'verified_at' => now()]);

    expect(fn () => rdaRun(rdaTyped(['email' => 'taken@example.com'])))
        ->toThrow(ValidationException::class, 'already verified to another account');

    $claimer = T::user(T::profile('Owner', 'Unverified'));
    Contact::factory()->claimedBy($claimer->id)->create(['contact' => 'open@example.com', 'kind' => 'EMAIL', 'verified_at' => null]);

    $attempt = rdaRun(rdaTyped(['email' => 'open@example.com']));

    expect($attempt->exists)->toBeTrue()
        ->and(Contact::query()->where('contact', 'open@example.com')->value('claiming_user_id'))->toBe($claimer->id);
});

it('gives a person who has a profile but no donor record a donor record, not a second profile (R1.1)', function (): void {
    $profile = T::profile('Garcia', 'Maria');
    $profiles = Profile::query()->count();

    $attempt = rdaRun([
        'profile_id' => $profile->id,
        'email' => 'maria@example.com',
        'photo' => 'profiles/maria.jpg',
    ]);

    expect(Profile::query()->count())->toBe($profiles)
        ->and($attempt->donor->profile_id)->toBe($profile->id);
});

it('refuses typed details that match a profile on file, and makes no second profile (R1.1, R4.1)', function (): void {
    Profile::factory()->create([
        'last_name' => 'Navarro', 'first_name' => 'Perlita', 'middle_name' => '', 'suffix' => null,
        'sex' => 'FEMALE', 'birthdate' => '1999-11-07', 'barangay_id' => rdaBarangayId(0),
    ]);
    $profiles = Profile::query()->count();

    expect(fn () => rdaRun(rdaTyped(['last_name' => 'Navarro', 'first_name' => 'Perlita', 'birthdate' => '1999-11-07'])))
        ->toThrow(ValidationException::class, 'already on file');

    expect(Profile::query()->count())->toBe($profiles)
        ->and(DonationAttempt::query()->count())->toBe(0);
});

it('starts an eligible existing donor without making a second donor record (R4.1)', function (): void {
    $donor = T::donor(T::profile('Regular', 'Ricky'));
    $contact = Contact::factory()->create();
    $donor->claimedContacts()->create(['contact_id' => $contact->id]);

    $attempt = rdaRun(['profile_id' => $donor->profile_id, 'photo' => 'profiles/ricky.jpg', 'contact_answers' => [$contact->id => 'keep']]);

    expect($attempt->donor_id)->toBe($donor->id)
        ->and(Donor::query()->count())->toBe(1);
});

it('records a new donor aged 16 and aged 65 and refuses one a day short of 16 or a day past 65 (R1.16, R4.1)', function (int $years, int $days, bool $accepted): void {
    $birthdate = now()->subYearsNoOverflow($years)->addDays($days)->toDateString();
    $profiles = Profile::query()->count();

    $run = fn () => rdaRun(rdaTyped(['last_name' => 'Edge'.uniqid(), 'email' => uniqid().'@example.com', 'birthdate' => $birthdate, 'parental_consent' => true]));

    if ($accepted) {
        expect($run()->exists)->toBeTrue();

        return;
    }

    expect($run)->toThrow(ValidationException::class);
    expect(Profile::query()->count())->toBe($profiles);
})->with([
    'turns 16 today' => [16, 0, true],
    'a day short of 16' => [16, 1, false],
    'aged 65, turns 66 tomorrow' => [66, 1, true],
    'turned 66 today' => [66, 0, false],
]);

it('does not start an attempt for a person past 65, with a donor record or without one (R4.1)', function (): void {
    $donor = T::donor(T::profile('Elder', 'Ernesto'));
    $donor->profile->update(['birthdate' => now()->subYearsNoOverflow(66)->toDateString()]);
    $noRecord = T::profile('Elder', 'Elena');
    $noRecord->update(['birthdate' => now()->subYearsNoOverflow(70)->toDateString()]);

    expect(fn () => rdaRun(['profile_id' => $donor->profile_id, 'email' => 'ernesto@example.com', 'photo' => 'profiles/e.jpg']))->toThrow(ValidationException::class)
        ->and(fn () => rdaRun(['profile_id' => $noRecord->id, 'email' => 'elena@example.com', 'photo' => 'profiles/e2.jpg']))->toThrow(ValidationException::class);

    expect(DonationAttempt::query()->count())->toBe(0);
});

it('requires a parent\'s consent for a donor of 16 or 17 on the day of the attempt, and keeps it only for them (R4.1)', function (): void {
    $seventeen = now()->subYears(17)->toDateString();

    $minor = rdaRun(rdaTyped(['last_name' => 'Minor', 'email' => 'minor@example.com', 'birthdate' => $seventeen, 'parental_consent' => true]));
    $adult = rdaRun(rdaTyped(['last_name' => 'Adult', 'email' => 'adult@example.com', 'parental_consent' => true]));

    expect($minor->parental_consent)->toBeTrue()
        ->and($adult->parental_consent)->toBeFalse();

    // Without the consent nothing is created: no profile, no donor record, no attempt.
    expect(fn () => rdaRun(rdaTyped(['last_name' => 'Unticked', 'email' => 'unticked@example.com', 'birthdate' => $seventeen])))
        ->toThrow(ValidationException::class, 'consent');

    expect(DonationAttempt::query()->count())->toBe(2)
        ->and(Profile::query()->where('last_name', 'Unticked')->exists())->toBeFalse();
});

it('does not send a person of 16 or 17 on from the Review step until a parent has consented (R4.1)', function (): void {
    $profile = T::profile('Teen', 'Tomas');
    $profile->update(['birthdate' => now()->subYears(17)->subDays(40)->toDateString()]);
    $fields = ['profile_id' => $profile->id, 'email' => 'tomas@example.com', 'target' => 'inventory'];

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm($fields + ['parental_consent' => false])
        ->call('submit')
        ->assertHasFormErrors(['parental_consent']);

    expect(DonationAttempt::query()->count())->toBe(0);
});

it('carries the consent from the wizard for a person picked from the list (R4.1)', function (): void {
    $profile = T::profile('Teen', 'Tomas');
    $profile->update(['birthdate' => now()->subYears(16)->subDays(40)->toDateString()]);

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $profile->id, 'email' => 'tomas@example.com', 'target' => 'inventory', 'parental_consent' => true])
        ->call('submit')
        ->assertHasNoFormErrors();

    expect(DonationAttempt::query()->sole()->parental_consent)->toBeTrue();
});

it('refuses a typed birthdate past 65 on the Person step and accepts 65 (R4.1)', function (): void {
    $typed = rdaTyped(['last_name' => 'Late', 'birthdate' => now()->subYearsNoOverflow(66)->toDateString()]);
    unset($typed['barangay_id'], $typed['email']);

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm($typed + ['location' => rdaLocation()])
        ->goToNextWizardStep()
        ->goToNextWizardStep()
        ->assertHasFormErrors(['birthdate']);

    $typed['birthdate'] = now()->subYearsNoOverflow(66)->addDay()->toDateString();

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm($typed + ['location' => rdaLocation()])
        ->goToNextWizardStep()
        ->goToNextWizardStep()
        ->assertHasNoFormErrors(['birthdate']);
});

it('refuses a person who is currently donating (R4.1)', function (): void {
    $donor = T::donor(T::profile('Busy', 'Bea'));
    DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => $this->tenant->getKey(),
        'status' => DonationAttemptStatus::WaitingInterview->value,
    ]);

    expect(fn () => rdaRun(['profile_id' => $donor->profile_id, 'email' => 'bea@example.com', 'photo' => 'profiles/bea.jpg']))
        ->toThrow(ValidationException::class, 'is not available to donate today');
});

it('refuses a deferred person, and one who donated inside the interval, with the same words (R4.1, R6.3, B75)', function (): void {
    $deferred = T::donor(T::profile('Deferred', 'Dan'));
    $deferred->forceFill(['deferral_status' => DeferralSeverity::Permanent->value])->save();

    $recent = T::donor(T::profile('Recent', 'Rae'));
    DonationAttempt::factory()->create([
        'donor_id' => $recent->id,
        'blood_bank_id' => $this->tenant->getKey(),
        'status' => DonationAttemptStatus::Donated->value,
        'ended_at' => now()->subDays(10),
    ]);

    foreach ([$deferred, $recent] as $donor) {
        expect(fn () => rdaRun(['profile_id' => $donor->profile_id, 'email' => 'x@example.com', 'photo' => 'profiles/x.jpg']))
            ->toThrow(ValidationException::class, 'is not available to donate today');
    }
});

it('keeps a blocked profile blocked, and changes nothing, unless staff confirmed the person is here to donate (R2.2, R2.3)', function (): void {
    $stored = rdaBarangayId(1);
    $profile = T::profile('Barred', 'Bo');
    $profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value, 'barangay_id' => $stored])->save();

    expect(fn () => rdaRun(['profile_id' => $profile->id, 'barangay_id' => rdaBarangayId(0), 'email' => 'bo@example.com', 'photo' => 'profiles/bo.jpg']))
        ->toThrow(ValidationException::class, 'blocked');

    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Blocked)
        ->and($profile->fresh()->barangay_id)->toBe($stored)
        ->and(Donor::query()->count())->toBe(0);
});

it('unblocks a blocked person who is here to donate, and leaves their address as it is (R2.2, R2.3, R4.1)', function (): void {
    $profile = T::profile('Barred', 'Bia');
    $profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value, 'barangay_id' => rdaBarangayId(1)])->save();

    $attempt = rdaRun([
        'profile_id' => $profile->id,
        'unblock_blocked' => true,
        'email' => 'bia@example.com',
        'photo' => 'profiles/bia.jpg',
    ]);

    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Active)
        ->and($profile->fresh()->barangay_id)->toBe(rdaBarangayId(1))
        ->and($attempt->exists)->toBeTrue()
        ->and(rdaAudit('PROFILE_UNBLOCKED', $profile->id)?->details['reason'])->toBe('resumed_processing');
});

it('never changes a stored address, even when one is given (R1.16, R4.1)', function (): void {
    $profile = T::profile('Moved', 'Mo');
    $profile->forceFill(['barangay_id' => rdaBarangayId(1)])->save();

    rdaRun(['profile_id' => $profile->id, 'barangay_id' => rdaBarangayId(0), 'email' => 'mo@example.com', 'photo' => 'profiles/mo.jpg']);

    expect($profile->fresh()->barangay_id)->toBe(rdaBarangayId(1))
        ->and(rdaAudit('PROFILE_UPDATED', $profile->id)?->details['changes'] ?? [])->not->toHaveKey('address');
});

it('keeps the stored address of a person picked from the list, when none is given (R1.16)', function (): void {
    $profile = T::profile('Stays', 'Sol');
    $profile->forceFill(['barangay_id' => rdaBarangayId(1)])->save();

    rdaRun(['profile_id' => $profile->id, 'email' => 'sol@example.com', 'photo' => 'profiles/sol.jpg']);

    expect($profile->fresh()->barangay_id)->toBe(rdaBarangayId(1));
});

it('stores the photo on a new profile, and gives one to a person without one but never replaces one (R4.1)', function (): void {
    $attempt = rdaRun(rdaTyped(['photo' => 'profiles/nina.jpg']));

    expect($attempt->donor->profile->profile_img)->toBe('profiles/nina.jpg');

    $without = T::profile('Photo', 'None');
    rdaRun(['profile_id' => $without->id, 'email' => 'none@example.com', 'photo' => 'profiles/none.jpg']);

    expect($without->fresh()->profile_img)->toBe('profiles/none.jpg');

    $with = T::profile('Photo', 'Has');
    $with->forceFill(['profile_img' => 'profiles/has.jpg'])->save();
    rdaRun(['profile_id' => $with->id, 'email' => 'has@example.com', 'photo' => 'profiles/other.jpg']);

    expect($with->fresh()->profile_img)->toBe('profiles/has.jpg');
});

it('requires a photo in production and not while developing or testing (R4.1)', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    try {
        expect(fn () => rdaRun(rdaTyped()))->toThrow(ValidationException::class, 'photo');
        expect(Donor::query()->count())->toBe(0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }

    expect(rdaRun(rdaTyped())->exists)->toBeTrue();
});

it('asks for no contact from a person whose account already has one (R4.5)', function (): void {
    $profile = T::profile('Reachable', 'Rey');
    $user = T::user($profile);
    Contact::factory()->claimedBy($user->id)->create();

    $attempt = rdaRun(['profile_id' => $profile->id, 'photo' => 'profiles/rey.jpg']);

    expect($attempt->exists)->toBeTrue()
        ->and($attempt->donor->claimedContacts()->count())->toBe(0);
});

it('records who gave the contact and in what role (R4.5)', function (): void {
    $attempt = rdaRun(rdaTyped());

    $audit = rdaAudit('DONOR_CONTACT_CLAIMED', $attempt->donor_id);

    expect($audit)->not->toBeNull()
        ->and($audit->actor_id)->toBe($this->staffUser->id);
});

/** A donor with no account who claims a phone number and an email, as intake left them. */
function rdaDonorWithClaims(string $last = 'Regular'): array
{
    $donor = T::donor(T::profile($last, 'Rico'));
    $phone = Contact::factory()->create(['contact' => '+639171112222', 'kind' => 'PHONE_NUMBER']);
    $email = Contact::factory()->create(['contact' => 'rico@example.com', 'kind' => 'EMAIL']);
    $donor->claimedContacts()->create(['contact_id' => $phone->id]);
    $donor->claimedContacts()->create(['contact_id' => $email->id]);

    return [$donor, $phone, $email];
}

it('logs a contact the staff reconfirm, and removes one they do not, giving another in its place (R2.5, R4.5)', function (): void {
    [$donor, $phone, $email] = rdaDonorWithClaims();

    $attempt = rdaRun([
        'profile_id' => $donor->profile_id,
        'photo' => 'profiles/rico.jpg',
        'contact_answers' => [$phone->id => 'remove', $email->id => 'keep'],
        'phone' => '09189998888',
    ]);

    expect($attempt->donor->claimedContacts()->with('contact')->get()->pluck('contact.contact')->sort()->values()->all())
        ->toBe(['+639189998888', 'rico@example.com'])
        // Confirming changes nothing but the log; removing and giving are each logged, by the staff member.
        ->and(rdaAudit('CONTACT_RECONFIRMED', $donor->id)->actor_id)->toBe($this->staffUser->id)
        ->and(rdaAudit('DONOR_CONTACT_UNCLAIMED', $donor->id)->actor_id)->toBe($this->staffUser->id)
        ->and(rdaAudit('DONOR_CONTACT_CLAIMED', $donor->id)->actor_id)->toBe($this->staffUser->id);
});

it('refuses an attempt whose contacts were not all answered, would leave none, or doubles a kind, and changes nothing (R2.5, R4.5)', function (array $answers, array $extra, string $message): void {
    [$donor, $phone, $email] = rdaDonorWithClaims();
    $answers = collect($answers)->mapWithKeys(fn (string $answer, string $kind): array => [($kind === 'phone' ? $phone : $email)->id => $answer])->all();

    expect(fn () => rdaRun(['profile_id' => $donor->profile_id, 'photo' => 'profiles/rico.jpg', 'contact_answers' => $answers] + $extra))
        ->toThrow(ValidationException::class, $message);

    expect(DonationAttempt::query()->count())->toBe(0)
        ->and($donor->claimedContacts()->count())->toBe(2)
        ->and(Audit::query()->whereHas('action', fn ($query) => $query->whereIn('code', ['CONTACT_RECONFIRMED', 'DONOR_CONTACT_UNCLAIMED']))->count())->toBe(0);
})->with([
    'one left unanswered' => [['phone' => 'keep'], [], 'still correct or should be removed'],
    'all removed and none given' => [['phone' => 'remove', 'email' => 'remove'], [], 'email address or a phone number'],
    'a second phone number while one is kept' => [['phone' => 'keep', 'email' => 'keep'], ['phone' => '09189998888'], 'already has a phone number'],
]);

it('refuses an answer for a contact that is not the donor\'s (R2.5)', function (): void {
    [$donor, $phone, $email] = rdaDonorWithClaims();
    $stranger = Contact::factory()->create();

    expect(fn () => rdaRun(['profile_id' => $donor->profile_id, 'photo' => 'profiles/rico.jpg', 'contact_answers' => [$phone->id => 'keep', $email->id => 'keep', $stranger->id => 'remove']]))
        ->toThrow(ValidationException::class, 'not a contact on this donor');
});
// ------------------------------------------------------------------ the page

it('drops the contact step for a picked person who can already be reached (R4.5)', function (): void {
    $profile = T::profile('Reachable', 'Pia');
    Contact::factory()->claimedBy(T::user($profile)->id)->create();

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $profile->id])
        ->assertFormFieldHidden('email')
        ->assertFormFieldVisible('photo');
});

it('drops the photo step for a picked person who has one (R4.1)', function (): void {
    $profile = T::profile('Photographed', 'Pho');
    $profile->forceFill(['profile_img' => 'profiles/pho.jpg'])->save();

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $profile->id])
        ->assertFormFieldHidden('photo')
        ->assertFormFieldVisible('email');
});

it('starts the attempt for a new person and returns to the Donations list (R1.1, R4.1)', function (): void {
    $data = rdaTyped();
    unset($data['barangay_id'], $data['email']);

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm($data + ['location' => rdaLocation(), 'email' => 'nina.newcomer@example.com', 'target' => 'inventory'])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertNotified('Donation attempt started')
        ->assertRedirect(ListDonationAttempts::getUrl());

    $attempt = DonationAttempt::query()->firstOrFail();

    expect($attempt->donor->profile->first_name)->toBe('NINA')
        ->and($attempt->blood_bank_id)->toBe($this->tenant->getKey());
});

it('starts the attempt for a picked person without touching their stored address (R1.16, R4.1)', function (): void {
    $profile = T::profile('Picked', 'Pat');
    $profile->forceFill(['barangay_id' => rdaBarangayId(1)])->save();

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $profile->id, 'email' => 'pat@example.com', 'target' => 'inventory'])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(ListDonationAttempts::getUrl());

    expect($profile->fresh()->barangay_id)->toBe(rdaBarangayId(1))
        ->and(DonationAttempt::query()->count())->toBe(1);
});

it('asks about each claimed contact of a donor with no account, applies the answers, and offers to create their account (R2.5, R1.16)', function (): void {
    [$donor, $phone, $email] = rdaDonorWithClaims('Pagey');

    $page = Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $donor->profile_id, 'target' => 'inventory', 'contact_answers' => [$phone->id => 'keep']])
        ->call('submit')
        ->assertHasFormErrors(["contact_answers.{$email->id}"]);

    $page->fillForm(['contact_answers' => [$phone->id => 'keep', $email->id => 'remove']])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(ListDonationAttempts::getUrl());

    $notification = collect(session('filament.notifications'))->firstWhere('title', 'Donation attempt started');

    expect($donor->claimedContacts()->count())->toBe(1)
        ->and($notification['actions'][0]['url'])->toBe(RegisterAccount::getUrl(['profile' => $donor->profile_id]));
});

it('offers no account to someone who already has one (R1.16)', function (): void {
    $profile = T::profile('Haver', 'Hal');
    Contact::factory()->claimedBy(T::user($profile)->id)->create();

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $profile->id, 'target' => 'inventory'])
        ->call('submit')
        ->assertRedirect(ListDonationAttempts::getUrl());

    expect(collect(session('filament.notifications'))->firstWhere('title', 'Donation attempt started')['actions'])->toBeEmpty();
});
it('refuses typed details that match a person on file, and tells staff to search for them (R1.1)', function (): void {
    Profile::factory()->create([
        'last_name' => 'Navarro', 'first_name' => 'Perlita', 'middle_name' => '', 'suffix' => null,
        'sex' => 'FEMALE', 'birthdate' => '1999-11-07', 'barangay_id' => rdaBarangayId(0),
    ]);

    $typed = rdaTyped(['last_name' => 'Navarro', 'first_name' => 'Perlita', 'birthdate' => '1999-11-07']);
    unset($typed['barangay_id'], $typed['email']);

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm($typed + ['location' => rdaLocation()])
        ->goToNextWizardStep()
        ->goToNextWizardStep()
        ->assertHasFormErrors(['birthdate'])
        ->assertSet('data.profile_id', null)
        ->assertSee('already on file');

    expect(Profile::query()->where('last_name', 'Navarro')->count())->toBe(1);
});

it('refuses typed details that match a person who is currently donating (R4.1)', function (): void {
    $profile = Profile::factory()->create([
        'last_name' => 'Busy', 'first_name' => 'Barry', 'middle_name' => '', 'suffix' => null,
        'sex' => 'MALE', 'birthdate' => '1990-03-03', 'barangay_id' => rdaBarangayId(0),
    ]);
    DonationAttempt::factory()->create([
        'donor_id' => T::donor($profile)->id,
        'blood_bank_id' => $this->tenant->getKey(),
        'status' => DonationAttemptStatus::WaitingInterview->value,
    ]);

    $typed = rdaTyped(['last_name' => 'Busy', 'first_name' => 'Barry', 'sex' => 'MALE', 'birthdate' => '1990-03-03']);
    unset($typed['barangay_id'], $typed['email']);

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm($typed + ['location' => rdaLocation()])
        ->goToNextWizardStep()
        ->goToNextWizardStep()
        ->assertHasFormErrors(['birthdate']);
});

it('refuses typed details that match a blocked person too, and they are picked from the search (R2.2, R2.3)', function (): void {
    Profile::factory()->create([
        'last_name' => 'Barred', 'first_name' => 'Bruno', 'middle_name' => '', 'suffix' => null,
        'sex' => 'MALE', 'birthdate' => '1988-08-08', 'barangay_id' => rdaBarangayId(0),
        'block_status' => ProfileBlockStatus::Blocked->value,
    ]);

    $typed = rdaTyped(['last_name' => 'Barred', 'first_name' => 'Bruno', 'sex' => 'MALE', 'birthdate' => '1988-08-08']);
    unset($typed['barangay_id'], $typed['email']);

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm($typed + ['location' => rdaLocation()])
        ->goToNextWizardStep()
        ->goToNextWizardStep()
        ->assertHasFormErrors(['birthdate']);
});

it('will not start a blocked person\'s attempt without the confirmation, and shows why on the field (R2.2)', function (): void {
    $profile = T::profile('Barred', 'Bela');
    $profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value])->save();

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $profile->id, 'email' => 'bela@example.com', 'target' => 'inventory'])
        ->call('submit')
        ->assertHasFormErrors(['unblock_blocked']);

    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Blocked)
        ->and(DonationAttempt::query()->count())->toBe(0);
});

// ------------------------------------------------------------- the review step

it('shows a verified user\'s verified contacts in the summary, and not their unverified ones (R4.1, R4.5)', function (): void {
    $profile = T::profile('Verified', 'Vera');
    $user = T::user($profile);
    Contact::factory()->claimedBy($user->id)->create(['contact' => 'vera.verified@example.com', 'kind' => 'EMAIL', 'verified_at' => now()]);
    Contact::factory()->claimedBy($user->id)->create(['contact' => 'vera.other@example.com', 'kind' => 'EMAIL', 'verified_at' => null]);

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $profile->id])
        ->assertSee('vera.verified@example.com')
        ->assertDontSee('vera.other@example.com');
});

it('shows the selected person and destination in the review (R4.1)', function (): void {
    $profile = Profile::factory()->create([
        'last_name' => 'Navarro', 'first_name' => 'Perlita', 'middle_name' => 'Reyes', 'suffix' => null,
        'sex' => 'FEMALE', 'birthdate' => '1999-11-07', 'profile_img' => 'profiles/perlita.jpg',
        'barangay_id' => rdaBarangayId(0),
    ]);

    $page = Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $profile->id])
        ->assertSee('NAVARRO')
        ->assertSee('PERLITA')
        ->assertSee('REYES')
        ->assertSee('This blood bank\'s inventory');

    $document = new DOMDocument;
    @$document->loadHTML($page->html());
    $images = (new DOMXPath($document))->query('//img[contains(@src, "profiles/perlita.jpg")]');
    expect($images->length)->toBeGreaterThan(0);

});

it('shows a new person in the review as a new profile, with the details typed (R4.1)', function (): void {
    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['last_name' => 'Newcomer', 'first_name' => 'Nia', 'middle_name' => 'Cruz', 'email' => 'nia.new@example.com'])
        ->assertSee('Newcomer')
        ->assertSee('Nia')
        ->assertSee('Cruz')
        ->assertSee('nia.new@example.com');
});

it('keeps a stored photo\'s URL relative to the request, so it loads on whatever host the app is served from (R1.1)', function (): void {
    config(['app.url' => 'http://localhost']);
    config(['filesystems.disks.public.url' => 'http://localhost/storage']);

    $profile = Profile::factory()->create(['profile_img' => 'profiles/relative.jpg']);

    expect($profile->avatar_url)->toBe(asset('storage/profiles/relative.jpg'))
        ->and(filter_var($profile->avatar_url, FILTER_VALIDATE_URL))->not->toBeFalse();
});

// ---------------------------------------------------- source, drive and start (drafted R5.3, R4.1)

/** The data of a picked person, ready to be run with a source and a start. */
function rdaPicked(string $last = 'Sourced'): array
{
    return ['profile_id' => T::profile($last, 'Pat')->id, 'email' => strtolower($last).'@example.com'];
}

it('records an attempt from an ongoing blood drive this bank hosts (R5.3)', function (): void {
    $drive = BloodDrive::factory()->hostedBy($this->tenant)->ongoing()->create();

    $attempt = rdaRun(rdaPicked() + ['source' => 'drive', 'from_blood_drive_id' => $drive->getKey()]);

    expect($attempt->from_blood_drive_id)->toBe($drive->getKey());
});

it('records an attempt from a finished drive, begun now or at a stated time, and flags it outside the hours (R5.3)', function (): void {
    $drive = BloodDrive::factory()->hostedBy($this->tenant)->finished()->create();

    $now = rdaRun(rdaPicked('Nowish') + ['source' => 'drive', 'from_blood_drive_id' => $drive->getKey(), 'start_mode' => 'now']);

    $inside = rdaRun(rdaPicked('Inside') + [
        'source' => 'drive',
        'from_blood_drive_id' => $drive->getKey(),
        'start_mode' => 'earlier',
        'started_at' => $drive->start->copy()->addHour()->format('Y-m-d H:i'),
    ]);

    $details = fn (DonationAttempt $attempt): array => $attempt->timeline()->firstOrFail()->details;

    expect($now->from_blood_drive_id)->toBe($drive->getKey())
        ->and($details($now))->toHaveKey('outside_drive_window', true)
        ->and($inside->started_at->equalTo($drive->start->copy()->addHour()->startOfMinute()))->toBeTrue()
        ->and($details($inside))->not->toHaveKey('outside_drive_window');
});

it('starts at a stated time for this blood bank too, with no drive (R4.1)', function (): void {
    $stated = now()->subDays(2)->setTime(9, 30);

    $attempt = rdaRun(rdaPicked('OwnBank') + ['source' => 'facility', 'start_mode' => 'earlier', 'started_at' => $stated->format('Y-m-d H:i')]);

    expect($attempt->from_blood_drive_id)->toBeNull()
        ->and($attempt->started_at->equalTo($stated))->toBeTrue();
});

it('ignores a drive left over from a different source (R4.1)', function (): void {
    $drive = BloodDrive::factory()->hostedBy($this->tenant)->ongoing()->create();

    $attempt = rdaRun(rdaPicked('Switched') + ['source' => 'facility', 'from_blood_drive_id' => $drive->getKey()]);

    expect($attempt->from_blood_drive_id)->toBeNull();
});

it('refuses a drive source with no drive chosen, and a drive that cannot be linked, leaving nothing behind (R5.3)', function (): void {
    $upcoming = BloodDrive::factory()->hostedBy($this->tenant)->create();
    $foreign = BloodDrive::factory()->hostedBy(T::facility('Other Bank'))->ongoing()->create();

    expect(fn () => rdaRun(rdaPicked('NoDrive') + ['source' => 'drive']))
        ->toThrow(ValidationException::class, 'Choose the blood drive')
        ->and(fn () => rdaRun(rdaPicked('Upcoming') + ['source' => 'drive', 'from_blood_drive_id' => $upcoming->getKey()]))
        ->toThrow(ValidationException::class, 'not started')
        ->and(fn () => rdaRun(rdaPicked('Foreign') + ['source' => 'drive', 'from_blood_drive_id' => $foreign->getKey()]))
        ->toThrow(ValidationException::class, 'hosting facility');

    expect(DonationAttempt::query()->count())->toBe(0);
});

it('refuses a stated time in the future, one before the donor could have donated, and a missing one (R4.1, R6.3)', function (): void {
    $profile = T::profile('Recent', 'Rey');
    $donor = T::donor($profile);

    DonationAttempt::factory()->create([
        'donor_id' => $donor->getKey(),
        'blood_bank_id' => $this->tenant->getKey(),
        'status' => DonationAttemptStatus::Donated->value,
        'started_at' => now()->subDays(97),
        'ended_at' => now()->subDays(96),
    ]);

    $base = ['profile_id' => $profile->id, 'email' => 'rey@example.com', 'start_mode' => 'earlier'];

    expect(fn () => rdaRun($base + ['started_at' => now()->addHour()->format('Y-m-d H:i')]))
        ->toThrow(ValidationException::class, 'future')
        ->and(fn () => rdaRun($base + ['started_at' => now()->subDays(100)->format('Y-m-d H:i')]))
        ->toThrow(ValidationException::class, 'could not donate before')
        ->and(fn () => rdaRun($base))
        ->toThrow(ValidationException::class, 'Give the time');

    // the day they could first donate is the first moment accepted
    $earliest = now()->subDays(96)->addDays(90)->startOfDay();

    expect(rdaRun($base + ['started_at' => $earliest->format('Y-m-d H:i')])->started_at->equalTo($earliest))->toBeTrue();
});

it('opens on the source, skips the drive list for this blood bank, and shows it for a drive (R5.3)', function (): void {
    BloodDrive::factory()->hostedBy($this->tenant)->ongoing()->create(['venue_name' => 'Cogon Gym']);

    Livewire::test(RecordDonationAttempt::class)
        ->assertSee('This blood bank')
        ->assertSee('A blood drive')
        ->goToNextWizardStep()
        ->assertFormFieldHidden('from_blood_drive_id')
        ->assertDontSee('Cogon Gym');

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['source' => 'drive'])
        ->assertFormFieldVisible('from_blood_drive_id')
        ->goToNextWizardStep()
        ->assertSee('Cogon Gym');
});

it('lists only the drives this bank can link to: started, not cancelled, hosted or accepted (R5.3)', function (): void {
    $other = T::facility('Other Host Bank');

    BloodDrive::factory()->hostedBy($this->tenant)->ongoing()->create(['venue_name' => 'Ongoing Plaza']);
    BloodDrive::factory()->hostedBy($this->tenant)->finished()->create(['venue_name' => 'Finished Hall']);
    BloodDrive::factory()->hostedBy($this->tenant)->create(['venue_name' => 'Upcoming Court']);
    BloodDrive::factory()->hostedBy($this->tenant)->finished()->create(['venue_name' => 'Cancelled Dome', 'cancelled_at' => now()->subDays(5)]);
    BloodDrive::factory()->hostedBy($other)->ongoing()->create(['venue_name' => 'Foreign Park']);

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['source' => 'drive'])
        ->assertFormFieldVisible('from_blood_drive_id')
        ->goToNextWizardStep()
        ->assertSee('Ongoing Plaza')
        ->assertSee('Finished Hall')
        ->assertDontSee('Upcoming Court')
        ->assertDontSee('Cancelled Dome')
        ->assertDontSee('Foreign Park');
});

it('opens on every drive running now, filled to five with the latest finished ones (R5.3)', function (): void {
    foreach (range(1, 4) as $n) {
        BloodDrive::factory()->hostedBy($this->tenant)->create([
            'venue_name' => "Finished {$n}",
            'start' => now()->subDays($n * 10)->setTime(8, 0),
            'end' => now()->subDays($n * 10)->setTime(17, 0),
        ]);
    }
    BloodDrive::factory()->hostedBy($this->tenant)->ongoing()->create(['venue_name' => 'Running One']);
    BloodDrive::factory()->hostedBy($this->tenant)->ongoing()->create(['venue_name' => 'Running Two']);

    Livewire::test(RecordDonationAttempt::class)
        ->call('searchDrives', '')
        ->assertReturned(fn (array $result): bool => $result['total'] === 5
            && collect($result['drives'])->pluck('venue')->sort()->values()->all() === ['Finished 1', 'Finished 2', 'Finished 3', 'Running One', 'Running Two']
            && collect($result['drives'])->take(2)->pluck('ongoing')->every(fn ($on) => $on === true));
});

it('shows every drive running when there are more than five, and no finished one (R5.3)', function (): void {
    foreach (range(1, 7) as $n) {
        BloodDrive::factory()->hostedBy($this->tenant)->ongoing()->create(['venue_name' => "Running {$n}"]);
    }
    BloodDrive::factory()->hostedBy($this->tenant)->finished()->create(['venue_name' => 'Old Hall']);

    Livewire::test(RecordDonationAttempt::class)
        ->call('searchDrives', '')
        ->assertReturned(fn (array $result): bool => count($result['drives']) === 7
            && ! collect($result['drives'])->pluck('venue')->contains('Old Hall'));
});

it('finds an old drive by search, by venue, by the host\'s name or by date, with no age limit (R5.3)', function (): void {
    $old = BloodDrive::factory()->hostedBy($this->tenant)->create([
        'venue_name' => 'Ancient Hall',
        'complete_address' => 'Brgy. Linao, Ormoc City',
        'start' => Carbon::create(2025, 3, 14, 8, 0, 0),
        'end' => Carbon::create(2025, 3, 14, 17, 0, 0),
    ]);

    $found = fn (string $term): Closure => fn (array $result): bool => collect($result['drives'])->pluck('id')->contains($old->getKey());

    Livewire::test(RecordDonationAttempt::class)
        ->call('searchDrives', 'ancient')->assertReturned($found('ancient'))
        ->call('searchDrives', 'Linao')->assertReturned($found('Linao'))
        ->call('searchDrives', 'Mar 14')->assertReturned($found('Mar 14'))
        ->call('searchDrives', 'Ormoc Blood Bank')->assertReturned($found('Ormoc Blood Bank'));
});

it('searches the host\'s complete name too, and is capped with the match count (R5.3)', function (): void {
    $tenantFull = $this->tenant->fullName;

    foreach (range(1, 12) as $n) {
        BloodDrive::factory()->hostedBy($this->tenant)->finished()->create(['venue_name' => "Match {$n}"]);
    }

    Livewire::test(RecordDonationAttempt::class)
        ->call('searchDrives', 'Match')
        ->assertReturned(fn (array $result): bool => count($result['drives']) === 10 && $result['total'] === 12);

    if (filled($tenantFull)) {
        Livewire::test(RecordDonationAttempt::class)
            ->call('searchDrives', $tenantFull)
            ->assertReturned(fn (array $result): bool => $result['total'] >= 12);
    }
});

it('never searches up a drive that cannot be linked (R5.3)', function (): void {
    BloodDrive::factory()->hostedBy($this->tenant)->create(['venue_name' => 'Zeta Upcoming']);
    BloodDrive::factory()->hostedBy($this->tenant)->finished()->create(['venue_name' => 'Zeta Cancelled', 'cancelled_at' => now()->subDays(5)]);
    BloodDrive::factory()->hostedBy(T::facility('Elsewhere Bank'))->ongoing()->create(['venue_name' => 'Zeta Foreign']);
    BloodDrive::factory()->hostedBy($this->tenant)->finished()->create(['venue_name' => 'Zeta Real']);

    Livewire::test(RecordDonationAttempt::class)
        ->call('searchDrives', 'Zeta')
        ->assertReturned(fn (array $result): bool => collect($result['drives'])->pluck('venue')->all() === ['Zeta Real']);
});
it('says there is nothing to link to when no drive qualifies, and will not move on without one (R5.3)', function (): void {
    BloodDrive::factory()->hostedBy($this->tenant)->create(['venue_name' => 'Upcoming Court']);

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['source' => 'drive'])
        ->assertFormFieldVisible('from_blood_drive_id')
        ->goToNextWizardStep()
        ->assertSee('There is no blood drive to link to')
        ->goToNextWizardStep()
        ->assertHasFormErrors(['from_blood_drive_id']);
});

it('starts the attempt from the wizard with a drive and a stated time (R4.1, R5.3)', function (): void {
    $drive = BloodDrive::factory()->hostedBy($this->tenant)->finished()->create();
    $profile = T::profile('Wizard', 'Wes');
    $stated = $drive->start->copy()->addHours(2)->startOfMinute();

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm([
            'source' => 'drive',
            'from_blood_drive_id' => $drive->getKey(),
            'profile_id' => $profile->id,
            'email' => 'wes@example.com',
            'start_mode' => 'earlier',
            'started_at' => $stated->format('Y-m-d H:i'),
            'target' => 'inventory',
        ])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertNotified('Donation attempt started')
        ->assertRedirect(ListDonationAttempts::getUrl());

    $attempt = DonationAttempt::query()->firstOrFail();

    expect($attempt->from_blood_drive_id)->toBe($drive->getKey())
        ->and($attempt->started_at->equalTo($stated))->toBeTrue();
});

it('puts a refused stated time on its own field (R4.1)', function (): void {
    $profile = T::profile('Early', 'Ed');

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm([
            'profile_id' => $profile->id,
            'email' => 'ed@example.com',
            'start_mode' => 'earlier',
            'started_at' => now()->addDay()->format('Y-m-d H:i'),
            'target' => 'inventory',
        ])
        ->call('submit')
        ->assertHasFormErrors(['started_at']);

    expect(DonationAttempt::query()->count())->toBe(0);
});

it('shows how long ago the stated time was on the review, and says when it is outside the drive (R4.1, R5.3)', function (): void {
    $drive = BloodDrive::factory()->hostedBy($this->tenant)->finished()->create();
    $profile = T::profile('Review', 'Rae');

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm([
            'source' => 'drive',
            'from_blood_drive_id' => $drive->getKey(),
            'profile_id' => $profile->id,
            'email' => 'rae@example.com',
            'start_mode' => 'earlier',
            'started_at' => $drive->end->copy()->addHours(3)->startOfMinute()->format('Y-m-d H:i'),
        ])
        ->assertSee('ago')
        ->assertSee('outside the drive');
});

it('starts an attempt toward an unverified facility\'s paper request, with a slot for each component it asks for (R4.1, R5.2)', function (array $components, array $slots): void {
    $outside = BloodUnitFixtures::unverifiedFacility();
    $profile = T::profile('Paper', 'Pia');

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm([
            'profile_id' => $profile->id,
            'email' => 'pia@example.com',
            'target' => 'unverified_request',
            'paper_facility_id' => $outside->bsf_id,
            'physician' => 'Dr. Lorna Reyes',
            'patient_name' => 'Maria Santos',
            'paper_blood_group' => 'A+',
            'paper_components' => rdaTicks($components),
        ])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertNotified('Donation attempt started');

    $attempt = DonationAttempt::query()->firstOrFail();
    $request = BloodRequest::query()->sole();

    // The request is private, for the patient, and the attempt is bound to it as to any other request.
    expect($attempt->request_id)->toBe($request->getKey())
        ->and($attempt->walkin_intended_bsf_id)->toBeNull()
        ->and($request)
        ->from_unverified_bsf_id->toBe($outside->getKey())
        ->from_verified_bsf_id->toBe($this->tenant->getKey())
        ->patient_name->toBe('MARIA SANTOS')
        ->blood_type->toBe('A')
        ->rh_factor->toBe('POSITIVE')
        ->published_at->toBeNull()
        ->and($request->units()->pluck('component')->sort()->values()->all())->toBe($slots);
})->with([
    'whole blood' => [['WHOLE_BLOOD'], ['WHOLE_BLOOD']],
    'two components' => [['PACKED_RBC', 'PLATELETS'], ['PACKED_RBC', 'PLATELETS']],
]);

it('makes the paper request for the donor\'s own blood type when it is known, and for the one asked for when it is not (R4.1, R5.2)', function (?string $donorGroup, string $asked, array $components, string $type, string $rh): void {
    $outside = BloodUnitFixtures::unverifiedFacility();
    $donor = T::donor(T::profile('Known', 'Kit'));
    $donor->forceFill($donorGroup === null
        ? ['blood_type' => null, 'rh_factor' => null]
        : ['blood_type' => substr($donorGroup, 0, -1), 'rh_factor' => str_ends_with($donorGroup, '+') ? 'POSITIVE' : 'NEGATIVE'])->save();

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm([
            'profile_id' => $donor->profile_id,
            'email' => 'kit@example.com',
            'target' => 'unverified_request',
            'paper_facility_id' => $outside->bsf_id,
            'physician' => 'Dr. Lorna Reyes',
            'patient_name' => 'Maria Santos',
            'paper_blood_group' => $asked,
            'paper_components' => rdaTicks($components),
        ])
        ->call('submit')
        ->assertHasNoFormErrors();

    $request = BloodRequest::query()->sole();

    expect($request)->blood_type->toBe($type)->rh_factor->toBe($rh)
        ->and($request->units()->pluck('component')->sort()->values()->all())->toBe($components);
})->with([
    'a known type is the request\'s, whatever the form holds' => ['A+', 'B-', ['WHOLE_BLOOD'], 'A', 'POSITIVE'],
    'a known type, with components' => ['O-', 'O-', ['FRESH_FROZEN_PLASMA', 'PACKED_RBC'], 'O', 'NEGATIVE'],
    'no type on record, the one the paper asks for' => [null, 'B-', ['PACKED_RBC'], 'B', 'NEGATIVE'],
]);
it('takes the first type the form lists when none is chosen: the first of the eight for a donor with no type on record (R4.1, B96)', function (): void {
    $outside = BloodUnitFixtures::unverifiedFacility();
    $profile = T::profile('Untyped', 'Una');

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm([
            'profile_id' => $profile->id,
            'email' => 'una@example.com',
            'target' => 'unverified_request',
            'paper_facility_id' => $outside->bsf_id,
            'physician' => 'Dr. Lorna Reyes',
            'patient_name' => 'Maria Santos',
            'paper_components' => rdaTicks(['WHOLE_BLOOD']),
        ])
        ->call('submit')
        ->assertHasNoFormErrors();

    expect(BloodRequest::query()->sole())->blood_type->toBe('A')->rh_factor->toBe('POSITIVE');
});

it('refuses a paper request with no unverified facility, no patient name or a mix of whole blood and components, and starts nothing (R4.1, R5.2)', function (string $case): void {
    $outside = BloodUnitFixtures::unverifiedFacility();
    $profile = T::profile('Refused', 'Rio');

    $data = [
        'profile_id' => $profile->id,
        'email' => 'rio@example.com',
        'target' => 'unverified_request',
        'paper_facility_id' => $outside->bsf_id,
        'physician' => 'Dr. Lorna Reyes',
        'patient_name' => 'Maria Santos',
        'paper_blood_group' => 'A+',
        'paper_components' => rdaTicks(['WHOLE_BLOOD']),
    ];

    $data = match ($case) {
        'no facility' => [...$data, 'paper_facility_id' => null],
        'a verified facility' => [...$data, 'paper_facility_id' => BloodUnitFixtures::facility('Verified Bank')->bsf_id],
        'no physician' => [...$data, 'physician' => ''],
        'no patient name' => [...$data, 'patient_name' => ''],
        'whole blood with a component' => [...$data, 'paper_components' => rdaTicks(['WHOLE_BLOOD', 'PLATELETS'])],
        'nothing asked for' => [...$data, 'paper_components' => rdaTicks([])],
    };

    Livewire::test(RecordDonationAttempt::class)->fillForm($data)->call('submit')->assertHasErrors();

    expect(DonationAttempt::query()->count())->toBe(0)
        ->and(BloodRequest::query()->count())->toBe(0);
})->with(['no facility', 'a verified facility', 'no physician', 'no patient name', 'whole blood with a component', 'nothing asked for']);

it('keeps nothing of a paper request when the target is another one (R4.1)', function (): void {
    $profile = T::profile('Changed', 'Chi');

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm([
            'profile_id' => $profile->id,
            'email' => 'chi@example.com',
            'target' => 'inventory',
            'paper_facility_id' => BloodUnitFixtures::unverifiedFacility()->bsf_id,
            'physician' => 'Dr. Lorna Reyes',
            'patient_name' => 'Maria Santos',
        ])
        ->call('submit')
        ->assertHasNoFormErrors();

    expect(DonationAttempt::query()->firstOrFail()->request_id)->toBeNull()
        ->and(BloodRequest::query()->count())->toBe(0);
});

it('starts an attempt for an unverified facility\'s stock, keeping the facility and how the blood is kept (R4.1)', function (): void {
    $outside = BloodUnitFixtures::unverifiedFacility();
    $profile = T::profile('Meant', 'Mel');

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm([
            'profile_id' => $profile->id,
            'email' => 'mel@example.com',
            'target' => 'other_facility',
            'walkin_intended_bsf_id' => $outside->bsf_id,
            'walkin_collection_path' => 'QUARANTINED',
            'walkin_blood_group' => 'ANY',
        ])
        ->call('submit')
        ->assertHasNoFormErrors();

    expect(DonationAttempt::query()->firstOrFail())
        ->walkin_intended_bsf_id->toBe($outside->bsf_id)
        ->walkin_collection_path->toBe('QUARANTINED');
});

it('starts an attempt toward the open request chosen from the list, and asks for one (R4.1)', function (): void {
    $request = T::request($this->tenant, rdaStaff(), 'O', 'POSITIVE');
    T::requestUnit($request, 'WHOLE_BLOOD');
    $profile = T::profile('Wanting', 'Walt');

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $profile->id, 'email' => 'walt@example.com', 'target' => 'request'])
        ->call('submit')
        ->assertHasFormErrors(['request_id']);

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $profile->id, 'email' => 'walt@example.com', 'target' => 'request', 'request_id' => $request->getKey()])
        ->call('submit')
        ->assertHasNoFormErrors();

    expect(DonationAttempt::query()->sole()->request_id)->toBe($request->getKey());
});

it('lists a donor with a blood type on record only the requests asking for it, and refuses another (R4.1)', function (): void {
    $match = T::request($this->tenant, rdaStaff(), 'A', 'NEGATIVE');
    T::requestUnit($match, 'WHOLE_BLOOD');
    $other = T::request($this->tenant, rdaStaff(), 'O', 'POSITIVE');
    T::requestUnit($other, 'WHOLE_BLOOD');

    $typed = T::profile('Typed', 'Tina');
    $donor = T::donor($typed, 'A');
    $donor->update(['rh_factor' => 'NEGATIVE']);
    $untyped = T::profile('Unknown', 'Ula');

    $ids = fn (array $page): array => array_column($page['cards'], 'id');

    expect($ids(Livewire::test(RecordDonationAttempt::class)->set('data.profile_id', $typed->id)->instance()->openRequests('ours')))->toBe([$match->getKey()])
        // A donor with none on record is offered every open request: their type is found at initial screening.
        ->and($ids(Livewire::test(RecordDonationAttempt::class)->set('data.profile_id', $untyped->id)->instance()->openRequests('ours')))->toHaveCount(2);

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $typed->id, 'email' => 'tina@example.com', 'target' => 'request', 'request_id' => $other->getKey()])
        ->call('submit')
        ->assertHasFormErrors(['request_id']);

    expect(DonationAttempt::query()->count())->toBe(0);
});

it('takes back a chosen request when the Person step passes with a donor it is not for, and keeps one that still fits (R4.1, B185)', function (): void {
    $fits = T::request($this->tenant, rdaStaff(), 'A', 'NEGATIVE');
    T::requestUnit($fits, 'WHOLE_BLOOD');
    $other = T::request($this->tenant, rdaStaff(), 'O', 'POSITIVE');
    T::requestUnit($other, 'WHOLE_BLOOD');

    $typed = T::profile('Typed', 'Tina');
    T::donor($typed, 'A')->update(['rh_factor' => 'NEGATIVE']);
    Contact::factory()->claimedBy(T::user($typed)->id)->create();

    $page = fn (string $request) => Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $typed->id, 'target' => 'request', 'request_id' => $request])
        ->goToWizardStep(3);

    $page($other->getKey())->assertSet('data.request_id', null);
    $page($fits->getKey())->assertSet('data.request_id', $fits->getKey());
});

it('refuses on the Request step a request that is not for the donor, and says so on its field (R4.1, B185)', function (): void {
    $other = T::request($this->tenant, rdaStaff(), 'O', 'POSITIVE');
    T::requestUnit($other, 'WHOLE_BLOOD');

    $typed = T::profile('Typed', 'Tina');
    T::donor($typed, 'A')->update(['rh_factor' => 'NEGATIVE']);
    Contact::factory()->claimedBy(T::user($typed)->id)->create();

    // The request is put back after the Person step, as a page opened from a request's page or a restored draft would hold it.
    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $typed->id, 'target' => 'request'])
        ->goToWizardStep(3)
        ->set('data.request_id', $other->getKey())
        ->goToWizardStep(6)
        ->assertHasFormErrors(['request_id']);
});

it('does not validate or keep what was typed in the new-person form once a person is picked (R4.1)', function (): void {
    $profile = T::profile('Picked', 'Once');

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm([
            'last_name' => 'Typed', 'first_name' => 'Before', 'suffix' => 'not a suffix', 'birthdate' => '2020-01-01',
            'profile_id' => $profile->id, 'email' => 'once@example.com', 'target' => 'inventory',
        ])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertRedirect(ListDonationAttempts::getUrl());

    expect(Profile::query()->where('last_name', 'Typed')->exists())->toBeFalse()
        ->and(DonationAttempt::query()->count())->toBe(1);
});

it('starts an attempt for another facility\'s stock, keeping the facility, how the blood is kept and the blood type wanted (R4.1)', function (): void {
    $peer = T::facility('Receiving Blood Bank');
    $profile = T::profile('Meant', 'Mina');

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm([
            'profile_id' => $profile->id,
            'email' => 'mina@example.com',
            'target' => 'other_facility',
            'walkin_intended_bsf_id' => $peer->bsf_id,
            'walkin_collection_path' => 'QUARANTINED',
            'walkin_blood_group' => 'O-',
        ])
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertNotified('Donation attempt started');

    expect(DonationAttempt::query()->firstOrFail())
        ->walkin_intended_bsf_id->toBe($peer->bsf_id)
        ->walkin_collection_path->toBe('QUARANTINED')
        ->walkin_blood_type->toBe('O')
        ->walkin_rh_factor->toBe('NEGATIVE');
});

it('keeps no blood type when it is left as Any, and does not ask a donor who has one on record (R4.1)', function (?string $recorded, string $chosen): void {
    $peer = T::facility('Receiving Blood Bank');
    $donor = T::donor(T::profile('Known', 'Kim'));

    if ($recorded !== null) {
        $donor->forceFill(['blood_type' => 'A', 'rh_factor' => 'POSITIVE'])->save();
    }

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm([
            'profile_id' => $donor->profile_id,
            'email' => 'kim@example.com',
            'target' => 'other_facility',
            'walkin_intended_bsf_id' => $peer->bsf_id,
            'walkin_collection_path' => 'PROCESSING',
            'walkin_blood_group' => $chosen,
        ])
        ->call('submit')
        ->assertHasNoFormErrors();

    expect(DonationAttempt::query()->firstOrFail())
        ->walkin_collection_path->toBe('PROCESSING')
        ->walkin_blood_type->toBeNull()
        ->walkin_rh_factor->toBeNull();
})->with([
    'left as Any' => [null, 'ANY'],
    'a donor with a type on record' => ['A+', 'B-'],
]);

it('refuses another facility\'s stock for this facility, an unknown facility or none, and starts nothing (R4.1)', function (?int $facility): void {
    $profile = T::profile('Refused', 'Rae');

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm([
            'profile_id' => $profile->id,
            'email' => 'rae@example.com',
            'target' => 'other_facility',
            'walkin_intended_bsf_id' => $facility === 0 ? $this->tenant->bsf_id : $facility,
            'walkin_collection_path' => 'PROCESSING',
            'walkin_blood_group' => 'ANY',
        ])
        ->call('submit')
        ->assertHasErrors();

    expect(DonationAttempt::query()->count())->toBe(0);
})->with(['this facility' => [0], 'an unknown facility' => [999999], 'none chosen' => [null]]);

it('keeps nothing of another facility\'s stock when the target is this blood bank\'s inventory (R4.1)', function (): void {
    $peer = T::facility('Receiving Blood Bank');
    $profile = T::profile('Changed', 'Cam');

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm([
            'profile_id' => $profile->id,
            'email' => 'cam@example.com',
            'target' => 'inventory',
            'walkin_intended_bsf_id' => $peer->bsf_id,
            'walkin_collection_path' => 'QUARANTINED',
            'walkin_blood_group' => 'O-',
        ])
        ->call('submit')
        ->assertHasNoFormErrors();

    expect(DonationAttempt::query()->firstOrFail())
        ->walkin_intended_bsf_id->toBeNull()
        ->walkin_collection_path->toBeNull()
        ->walkin_blood_type->toBeNull();
});

it('starts the Facility step on the first facility, the blood processed to components and any blood type (R4.1)', function (): void {
    $first = T::facility('Aaron Blood Bank');
    T::facility('Zeta Blood Bank');

    Livewire::test(RecordDonationAttempt::class)
        ->assertSet('data.walkin_intended_bsf_id', $first->bsf_id)
        ->assertSet('data.walkin_collection_path', 'PROCESSING')
        ->assertSet('data.walkin_blood_group', 'ANY');
});

it('opens the Contact step with each contact on file selected as still correct, and keeps an answer already given (R2.5)', function (): void {
    [$donor, $phone, $email] = rdaDonorWithClaims('Defaulty');

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['profile_id' => $donor->profile_id, 'contact_answers' => [$email->id => 'remove']])
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->assertSet("data.contact_answers.{$phone->id}", 'keep')
        ->assertSet("data.contact_answers.{$email->id}", 'remove');
});

it('opens on a request from its page, with that request the donation\'s target, and says when it no longer waits for a unit (R4.1, R8.1)', function (): void {
    $staff = Filament::auth()->user()->bsfStaffAccount;
    $request = T::request($this->tenant, $staff, 'O', 'POSITIVE', published: true);
    T::requestUnit($request);

    Livewire::withQueryParams(['request' => $request->getKey()])->test(RecordDonationAttempt::class)
        ->assertSet('data.target', 'request')
        ->assertSet('data.request_id', $request->getKey())
        ->assertSet('preselectedRequest', $request->getKey());

    // A request with no slot waiting, or one nobody has: the wizard opens as usual, with the reason said.
    $full = T::request($this->tenant, $staff, 'O', 'POSITIVE', published: true);
    T::requestUnit($full, 'WHOLE_BLOOD', 'ON_SITE');

    foreach ([$full->getKey(), 'no-such-request'] as $id) {
        Livewire::withQueryParams(['request' => $id])->test(RecordDonationAttempt::class)
            ->assertSet('preselectedRequest', null)
            ->assertNotified('Not started for this request');
    }
});

it('offers Record donation attempt in the menu of this blood bank\'s own request, disabled once it waits for no unit, and not on another facility\'s (R4.1, R8.1)', function (): void {
    $staff = Filament::auth()->user()->bsfStaffAccount;
    $request = T::request($this->tenant, $staff, 'O', 'POSITIVE', published: true);
    T::requestUnit($request);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionVisible('recordDonation')
        ->assertActionEnabled('recordDonation')
        ->assertActionHasUrl('recordDonation', RecordDonationAttempt::getUrl(['request' => $request->getKey()]));

    $full = T::request($this->tenant, $staff, 'O', 'POSITIVE', published: true);
    T::requestUnit($full, 'WHOLE_BLOOD', 'ON_SITE');

    Livewire::test(ViewBloodRequest::class, ['record' => $full->getKey()])->assertActionDisabled('recordDonation');

    $other = T::facility('Other Blood Bank');
    $otherStaff = T::staff(T::user(T::profile('Other', 'Admin')), $other, BsfStaffRole::Administrator->value);
    $theirs = T::request($other, $otherStaff, 'O', 'POSITIVE', published: true);
    T::requestUnit($theirs);

    Livewire::test(ViewBloodRequest::class, ['record' => $theirs->getKey()])->assertActionHidden('recordDonation');
});
