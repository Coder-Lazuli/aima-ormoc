<?php

use App\Actions\SearchProfilesForDonationAction;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAttemptStatus;
use App\Enums\DonationSearchBlocker;
use App\Enums\ProfileBlockStatus;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\Profile;
use Illuminate\Support\Carbon;
use Tests\Support\DonationAttemptTestSupport as T;

/*
 * R4.1, R8.1, R2.2 — the search that opens "Record donation attempt": every
 * profile is searched, a person who cannot be started on an attempt is shown
 * with one reason, and a scanned donor account code finds that one person.
 */

beforeEach(function (): void {
    $this->bank = T::facility('Ormoc Blood Bank');
});

/** @return array<int, string|null> blocker label (or null) keyed by profile id */
function searchBlockers(string $term): array
{
    return app(SearchProfilesForDonationAction::class)->handle($term)
        ->mapWithKeys(fn ($match): array => [$match->profile->getKey() => $match->blocker?->label()])
        ->all();
}

it('finds people who have no account, a user account or a donor record (R4.1)', function (): void {
    $plain = T::profile('Searchable', 'Plain');
    $user = T::profile('Searchable', 'User');
    T::user($user);
    $donor = T::profile('Searchable', 'Donor');
    T::donor($donor);

    expect(array_keys(searchBlockers('Searchable')))
        ->toEqualCanonicalizing([$plain->id, $user->id, $donor->id]);
});

it('matches every word against the name parts, in any order (R4.1)', function (): void {
    $match = T::profile('Delacruz', 'Maria');
    T::profile('Delacruz', 'Pedro');

    expect(array_keys(searchBlockers('maria delacruz')))->toBe([$match->id])
        ->and(array_keys(searchBlockers('delacruz maria')))->toBe([$match->id]);
});

it('returns nothing for a term shorter than three characters (R4.1)', function (): void {
    T::profile('Abello', 'Ana');

    expect(searchBlockers('ab'))->toBe([])
        ->and(searchBlockers(''))->toBe([])
        ->and(searchBlockers('   '))->toBe([]);
});

it('treats a percent or underscore as text, not a wildcard (R4.1)', function (): void {
    T::profile('Wildcard', 'Wanda');

    expect(searchBlockers('%%%'))->toBe([])
        ->and(searchBlockers('W_ldcard'))->toBe([]);
});

it('returns at most 25 people (R4.1)', function (): void {
    foreach (range(1, 30) as $n) {
        T::profile('Crowd'.$n, 'Same');
    }

    expect(searchBlockers('Crowd'))->toHaveCount(SearchProfilesForDonationAction::LIMIT);
});

it('picks a person with no donor record, and a donor who is eligible (R4.1)', function (): void {
    $none = T::profile('Pickable', 'None');
    $donor = T::profile('Pickable', 'Donor');
    T::donor($donor);

    expect(searchBlockers('Pickable'))->toEqual([$none->id => null, $donor->id => null]);
});

it('says "Not available" for a donor who is donating, deferred or inside the interval, and never which (R4.1, R6.3, B75)', function (): void {
    $open = T::profile('Reason', 'Open');
    DonationAttempt::factory()->create([
        'donor_id' => T::donor($open)->id,
        'blood_bank_id' => $this->bank->getKey(),
        'status' => DonationAttemptStatus::WaitingInterview->value,
    ]);

    $indefinite = T::profile('Reason', 'Indefinite');
    T::donor($indefinite)->forceFill(['deferral_status' => DeferralSeverity::Indefinite->value])->save();

    $temporary = T::profile('Reason', 'Temporary');
    T::donor($temporary)->forceFill([
        'deferral_status' => DeferralSeverity::Temporary->value,
        'deferred_until' => now()->addDays(10)->toDateString(),
    ])->save();

    $recent = T::profile('Reason', 'Recent');
    DonationAttempt::factory()->create([
        'donor_id' => T::donor($recent)->id,
        'blood_bank_id' => $this->bank->getKey(),
        'status' => DonationAttemptStatus::Donated->value,
        'ended_at' => now()->subDays(30),
    ]);

    // A temporary deferral that has lapsed, and a donation past the interval, block nobody.
    $lapsed = T::profile('Reason', 'Lapsed');
    T::donor($lapsed)->forceFill([
        'deferral_status' => DeferralSeverity::Temporary->value,
        'deferred_until' => now()->subDay()->toDateString(),
    ])->save();

    $past = T::profile('Reason', 'Past');
    DonationAttempt::factory()->create([
        'donor_id' => T::donor($past)->id,
        'blood_bank_id' => $this->bank->getKey(),
        'status' => DonationAttemptStatus::Donated->value,
        'ended_at' => now()->subDays(100),
    ]);

    expect(searchBlockers('Reason'))->toEqual([
        $open->id => 'Not available',
        $indefinite->id => 'Not available',
        $temporary->id => 'Not available',
        $recent->id => 'Not available',
        $lapsed->id => null,
        $past->id => null,
    ]);
});

it('finds a blocked profile and marks it, so staff can be told what taking part does (R2.2, R2.3)', function (): void {
    $blocked = T::profile('Barred', 'Bea');
    $blocked->forceFill(['block_status' => ProfileBlockStatus::Blocked->value])->save();
    $open = T::profile('Barred', 'Ben');

    $matches = app(SearchProfilesForDonationAction::class)->handle('Barred')->keyBy(fn ($m) => $m->profile->getKey());

    expect($matches->keys()->all())->toEqualCanonicalizing([$blocked->id, $open->id])
        ->and($matches[$blocked->id]->isBlocked())->toBeTrue()
        ->and($matches[$blocked->id]->isSelectable())->toBeTrue()
        ->and($matches[$open->id]->isBlocked())->toBeFalse();
});

it('does not make a blocked donor pickable when they are also not eligible (R2.2, R4.1)', function (): void {
    $profile = T::profile('Barred', 'Deferred');
    T::donor($profile)->forceFill(['deferral_status' => DeferralSeverity::Permanent->value])->save();
    $profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value])->save();

    $match = app(SearchProfilesForDonationAction::class)->handle('Barred')->first();

    expect($match->isBlocked())->toBeTrue()
        ->and($match->isSelectable())->toBeFalse()
        ->and($match->blocker)->toBe(DonationSearchBlocker::NotAvailable);
});

it('tells staff what taking part does for a blocked person (R2.3)', function (): void {
    expect(SearchProfilesForDonationAction::blockedNotice())
        ->toContain('blocked')
        ->toContain('consent')
        ->toContain('unblocks');
});

it('carries the donor record on a match, and none for a person without one (R4.1)', function (): void {
    $donorProfile = T::profile('Carry', 'Donor');
    $donor = T::donor($donorProfile);
    $plain = T::profile('Carry', 'Plain');

    $matches = app(SearchProfilesForDonationAction::class)->handle('Carry')->keyBy(fn ($m) => $m->profile->getKey());

    expect($matches[$donorProfile->id]->donor?->is($donor))->toBeTrue()
        ->and($matches[$plain->id]->donor)->toBeNull()
        ->and($matches[$plain->id]->isSelectable())->toBeTrue();
});

it('finds exactly one person from a scanned donor account code (R8.1)', function (): void {
    $profile = T::profile('Scanned', 'Sam');
    T::donor($profile);
    $account = DonorAccount::factory()->create(['user_id' => T::user($profile)->id]);
    T::profile('Scanned', 'Other');

    $found = app(SearchProfilesForDonationAction::class)->handle('  '.$account->id.'  ');

    expect($found)->toHaveCount(1)
        ->and($found->first()->profile->is($profile))->toBeTrue();
});

it('shows a scanned donor who cannot donate with the reason, not nothing (R8.1)', function (): void {
    $profile = T::profile('Scanned', 'Busy');
    $donor = T::donor($profile);
    $account = DonorAccount::factory()->create(['user_id' => T::user($profile)->id]);
    DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => $this->bank->getKey(),
        'status' => DonationAttemptStatus::WaitingInterview->value,
    ]);

    $found = app(SearchProfilesForDonationAction::class)->handle((string) $account->id);

    expect($found->first()->blocker)->toBe(DonationSearchBlocker::NotAvailable);
});

it('finds a blocked donor from their code and marks them, but nobody from an unknown code (R2.2, R8.1)', function (): void {
    $profile = T::profile('Scanned', 'Barred');
    T::donor($profile);
    $account = DonorAccount::factory()->create(['user_id' => T::user($profile)->id]);
    $profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value])->save();

    $action = app(SearchProfilesForDonationAction::class);
    $found = $action->handle((string) $account->id);

    expect($found)->toHaveCount(1)
        ->and($found->first()->isBlocked())->toBeTrue()
        ->and($found->first()->isSelectable())->toBeTrue()
        ->and($action->handle('00000000-0000-4000-8000-000000000000'))->toBeEmpty()
        ->and(Donor::findByAccountCode((string) $account->id))->toBeNull();
});

it('agrees with the model on who may be started, for every case (R4.1)', function (): void {
    $cases = [];

    $cases['none'] = T::profile('Agree', 'None');

    $cases['eligible'] = T::profile('Agree', 'Eligible');
    T::donor($cases['eligible']);

    $cases['open'] = T::profile('Agree', 'Open');
    DonationAttempt::factory()->create([
        'donor_id' => T::donor($cases['open'])->id,
        'blood_bank_id' => $this->bank->getKey(),
        'status' => DonationAttemptStatus::WaitingInterview->value,
    ]);

    $cases['deferred'] = T::profile('Agree', 'Deferred');
    T::donor($cases['deferred'])->forceFill(['deferral_status' => DeferralSeverity::Permanent->value])->save();

    $cases['recent'] = T::profile('Agree', 'Recent');
    DonationAttempt::factory()->create([
        'donor_id' => T::donor($cases['recent'])->id,
        'blood_bank_id' => $this->bank->getKey(),
        'status' => DonationAttemptStatus::Donated->value,
        'ended_at' => now()->subDays(5),
    ]);

    foreach (app(SearchProfilesForDonationAction::class)->handle('Agree') as $match) {
        $donor = Donor::query()->where('profile_id', $match->profile->getKey())->first();

        expect($match->isSelectable())->toBe($donor === null || $donor->isEligibleForAttempt());
    }

    expect(Profile::query()->where('last_name', 'Agree')->count())->toBe(5);
});

it('matches typed details to an existing profile, ignoring case and a blank middle name (R4.1)', function (): void {
    $profile = T::profile('Typed', 'Tessa');
    $birthdate = Carbon::parse($profile->birthdate)->toDateString();
    $sex = $profile->sex instanceof BackedEnum ? $profile->sex->value : (string) $profile->sex;

    $match = app(SearchProfilesForDonationAction::class)->matchIdentity('TYPED', 'tessa', '', null, $sex, $birthdate);

    expect($match?->profile->is($profile))->toBeTrue()
        ->and($match->isSelectable())->toBeTrue()
        ->and($match->donor)->toBeNull();
});

it('returns nothing for typed details that match nobody, or a different birthdate (R4.1)', function (): void {
    $profile = T::profile('Typed', 'Nobody');
    $action = app(SearchProfilesForDonationAction::class);

    expect($action->matchIdentity('Typed', 'Somebody', '', null, 'MALE', Carbon::parse($profile->birthdate)->toDateString()))->toBeNull()
        ->and($action->matchIdentity('Typed', 'Nobody', '', null, 'MALE', '1900-01-01'))->toBeNull()
        ->and($action->matchIdentity('', '', '', null, '', ''))->toBeNull();
});

it('matches typed details of a donor who cannot donate, with the reason, so they are refused (R4.1)', function (): void {
    $profile = T::profile('Typed', 'Busy');
    $donor = T::donor($profile);
    DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => $this->bank->getKey(),
        'status' => DonationAttemptStatus::WaitingInterview->value,
    ]);

    $match = app(SearchProfilesForDonationAction::class)->matchIdentity('Typed', 'Busy', '', null, 'MALE', Carbon::parse($profile->birthdate)->toDateString());

    expect($match->isSelectable())->toBeFalse()
        ->and($match->blocker)->toBe(DonationSearchBlocker::NotAvailable);
});

it('matches typed details of a blocked profile and marks it blocked (R2.2)', function (): void {
    $profile = T::profile('Typed', 'Barred');
    $profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value])->save();

    $match = app(SearchProfilesForDonationAction::class)->matchIdentity('Typed', 'Barred', '', null, 'MALE', Carbon::parse($profile->birthdate)->toDateString());

    expect($match->isBlocked())->toBeTrue()
        ->and($match->isSelectable())->toBeTrue();
});
