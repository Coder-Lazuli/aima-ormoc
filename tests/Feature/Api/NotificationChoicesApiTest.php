<?php

use App\Enums\DonorNotificationGroup;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\DonorOperationalNotifBreak;
use App\Models\User;
use App\Services\Device\DeviceTrustService;

const CHOICES_API_DEVICE = '6d1f3a92-84b7-4c05-9e2a-1f7b3c5d8e40';

/** @return array{0: User, 1: array<string, string>} */
function choicesApiDonor(): array
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);

    app(DeviceTrustService::class)->trust($user, CHOICES_API_DEVICE, 'ANDROID', 'Choices test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => CHOICES_API_DEVICE])->save();

    return [$user, ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => CHOICES_API_DEVICE]];
}

function choicesApiContact(User $user, bool $notify = true): Contact
{
    return Contact::create([
        'contact' => fake()->unique()->safeEmail(),
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'notify' => $notify,
        'created_at' => now(),
        'verified_at' => now(),
    ]);
}

it('lists the four groups the web offers, all on until the donor switches one off, and no fixed break lengths (R6.4)', function (): void {
    [, $headers] = choicesApiDonor();

    $response = $this->withHeaders($headers)->getJson('/api/v1/donor/notification-choices')->assertOk();

    expect(collect($response->json('groups'))->pluck('key')->all())
        ->toBe(array_map(fn (DonorNotificationGroup $group): string => $group->value, DonorNotificationGroup::cases()))
        ->and(collect($response->json('groups'))->every(fn (array $group): bool => $group['enabled'] === true && $group['label'] !== '' && $group['description'] !== ''))->toBeTrue()
        ->and($response->json('break_until'))->toBeNull()
        // The length is the donor's to choose (a number and a unit): the contract no longer lists a few.
        ->and($response->json())->not->toHaveKey('break_lengths');
});

it('stores only the groups switched off, brings one back by switching it on, and leaves another donor alone (R6.4)', function (): void {
    [$user, $headers] = choicesApiDonor();
    [$other] = choicesApiDonor();

    $this->withHeaders($headers)->putJson('/api/v1/donor/notification-choices', [
        'groups' => ['BLOOD_REQUESTS' => false, 'DRIVE_CHANGES' => false],
    ])->assertOk();

    expect($user->donorAccount->notificationOptOuts()->get()->map(fn ($optOut) => $optOut->group)->all())
        ->toEqualCanonicalizing([DonorNotificationGroup::BloodRequests, DonorNotificationGroup::DriveChanges])
        ->and($other->donorAccount->notificationOptOuts()->count())->toBe(0);

    // A group left out of the request is left as it was; one sent as on comes back.
    $response = $this->withHeaders($headers)->putJson('/api/v1/donor/notification-choices', [
        'groups' => ['BLOOD_REQUESTS' => true],
    ])->assertOk();

    expect($user->donorAccount->notificationOptOuts()->count())->toBe(1)
        ->and(collect($response->json('groups'))->firstWhere('key', 'DRIVE_CHANGES')['enabled'])->toBeFalse()
        ->and(collect($response->json('groups'))->firstWhere('key', 'BLOOD_REQUESTS')['enabled'])->toBeTrue();
});

it('refuses a group the system does not have, or a switch that is not on or off (R6.4)', function (): void {
    [, $headers] = choicesApiDonor();

    $this->withHeaders($headers)->putJson('/api/v1/donor/notification-choices', ['groups' => ['SECURITY' => false]])
        ->assertUnprocessable();
    $this->withHeaders($headers)->putJson('/api/v1/donor/notification-choices', ['groups' => ['ELIGIBILITY' => 'maybe']])
        ->assertUnprocessable();
});

it('starts a break of the length the donor chose and ends it, keeping the choices through it (R6.4)', function (): void {
    [$user, $headers] = choicesApiDonor();
    $user->donorAccount->notificationOptOuts()->create(['group' => DonorNotificationGroup::DriveAnnouncements]);

    $response = $this->withHeaders($headers)->postJson('/api/v1/donor/notification-break', ['amount' => 2, 'unit' => 'weeks'])->assertOk();

    $break = DonorOperationalNotifBreak::query()->where('donor_acc_id', $user->donorAccount->getKey())->sole();
    expect($break->isRunning())->toBeTrue()
        ->and($break->break_until->isSameDay(now()->addDays(14)))->toBeTrue()
        ->and($response->json('break_until'))->not->toBeNull();

    $ended = $this->withHeaders($headers)->deleteJson('/api/v1/donor/notification-break')->assertOk();

    expect(DonorOperationalNotifBreak::query()->count())->toBe(0)
        ->and($ended->json('break_until'))->toBeNull()
        ->and($user->donorAccount->notificationOptOuts()->count())->toBe(1);
});

it('takes six months, the length the apps suggest, as 6 and months (R6.4)', function (): void {
    [$user, $headers] = choicesApiDonor();

    $this->withHeaders($headers)->postJson('/api/v1/donor/notification-break', ['amount' => 6, 'unit' => 'months'])->assertOk();

    $break = DonorOperationalNotifBreak::query()->where('donor_acc_id', $user->donorAccount->getKey())->sole();
    expect($break->break_until->isSameDay(now()->addMonthsNoOverflow(6)))->toBeTrue();
});

it('refuses a break without a whole number of one or more and a known unit, and stores nothing (R6.4)', function (array $body): void {
    [, $headers] = choicesApiDonor();

    $this->withHeaders($headers)->postJson('/api/v1/donor/notification-break', $body)->assertUnprocessable();

    expect(DonorOperationalNotifBreak::query()->count())->toBe(0);
})->with([
    'the old length in days' => [['days' => 14]],
    'no unit' => [['amount' => 2]],
    'no number' => [['unit' => 'weeks']],
    'zero' => [['amount' => 0, 'unit' => 'days']],
    'negative' => [['amount' => -3, 'unit' => 'weeks']],
    'part of a unit' => [['amount' => 1.5, 'unit' => 'months']],
    'not a number' => [['amount' => 'six', 'unit' => 'months']],
    'years' => [['amount' => 1, 'unit' => 'years']],
    'a capital' => [['amount' => 2, 'unit' => 'Weeks']],
]);

it('refuses a break longer than a year, with the reason, and stores nothing (R6.4)', function (int $amount, string $unit): void {
    [, $headers] = choicesApiDonor();

    $this->withHeaders($headers)->postJson('/api/v1/donor/notification-break', ['amount' => $amount, 'unit' => $unit])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['amount'])
        ->assertJsonPath('errors.amount.0', 'A break can last up to 1 year.');

    expect(DonorOperationalNotifBreak::query()->count())->toBe(0);
})->with([
    '13 months' => [13, 'months'],
    '53 weeks' => [53, 'weeks'],
    '400 days' => [400, 'days'],
]);

it('does not change the choices while a break is on, and says why (R6.4)', function (): void {
    [$user, $headers] = choicesApiDonor();
    $this->withHeaders($headers)->postJson('/api/v1/donor/notification-break', ['amount' => 1, 'unit' => 'weeks'])->assertOk();

    $this->withHeaders($headers)->putJson('/api/v1/donor/notification-choices', ['groups' => ['ELIGIBILITY' => false]])
        ->assertStatus(409)
        ->assertJsonStructure(['message']);

    expect($user->donorAccount->notificationOptOuts()->count())->toBe(0);
});

it('holds the notification choices until the Terms are accepted (R1.15)', function (): void {
    [$user, $headers] = choicesApiDonor();
    $user->forceFill(['termsconditions_consented' => false])->save();

    $this->withHeaders($headers)->getJson('/api/v1/donor/notification-choices')->assertForbidden();
});

it('switches delivery to one of the donor\'s own contacts off and on, whether or not it is verified (R6.1-EX3)', function (): void {
    [$user, $headers] = choicesApiDonor();
    $contact = choicesApiContact($user);

    $this->withHeaders($headers)->patchJson("/api/v1/donor/contacts/{$contact->id}", ['notify' => false])
        ->assertOk()
        ->assertJsonPath('data.notify', false);
    expect($contact->fresh()->notify)->toBeFalse();

    $this->withHeaders($headers)->patchJson("/api/v1/donor/contacts/{$contact->id}", ['notify' => true])
        ->assertOk()
        ->assertJsonPath('data.notify', true);
    expect($contact->fresh()->notify)->toBeTrue();
});

it("never switches delivery on someone else's contact, which reads as not found (R6.1-EX3)", function (): void {
    [, $headers] = choicesApiDonor();
    [$other] = choicesApiDonor();
    $theirs = choicesApiContact($other);

    $this->withHeaders($headers)->patchJson("/api/v1/donor/contacts/{$theirs->id}", ['notify' => false])->assertNotFound();

    expect($theirs->fresh()->notify)->toBeTrue();
});

it('needs the switch to be on or off to change a contact (R6.1-EX3)', function (): void {
    [$user, $headers] = choicesApiDonor();
    $contact = choicesApiContact($user);

    $this->withHeaders($headers)->patchJson("/api/v1/donor/contacts/{$contact->id}", [])->assertUnprocessable();
});
