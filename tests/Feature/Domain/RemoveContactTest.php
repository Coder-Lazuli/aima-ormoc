<?php

use App\Actions\ContactRemovalGuard;
use App\Actions\RemoveContactAction;
use App\Enums\AccountRole;
use App\Jobs\DeliverNotificationContact;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();
});
function removeMakeUser(): User
{
    return User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
}

function removeMakeContact(User $user, string $value, bool $verified = true): Contact
{
    return Contact::create([
        'contact' => $value,
        'kind' => str_contains($value, '@') ? 'EMAIL' : 'PHONE_NUMBER',
        'claiming_user_id' => $user->id,
        'user_claimed_at' => now(),
        'verified_at' => $verified ? now() : null,
        'created_at' => now(),
    ]);
}

it('lets a user remove one of their contacts and clears only the claim', function (): void {
    $user = removeMakeUser();
    $contact = removeMakeContact($user, 'one@example.com');
    removeMakeContact($user, 'two@example.com');

    $removed = app(RemoveContactAction::class)->handle($user, $contact);
    $notification = Notification::query()->firstOrFail();

    expect($removed->fresh()->claiming_user_id)->toBeNull()
        ->and($removed->fresh()->user_claimed_at)->toBeNull()
        ->and($removed->fresh()->verified_at)->toBeNull()
        ->and($removed->fresh()->claim_otp)->toBeNull()
        ->and($removed->fresh()->exists)->toBeTrue()
        ->and($notification->type()->is(NotificationType::where('code', 'CONTACT_UNCLAIMED')->first()))->toBeTrue()
        ->and($notification->notification)->toMatchArray([
            'contact_id' => $contact->id,
            'kind' => 'EMAIL',
        ])
        ->and(NotificationAudience::query()->where('notification_id', $notification->id)->value('role'))->toBe(AccountRole::All)
        ->and(NotificationAudience::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('records CONTACT_UNCLAIMED with the user as the actor', function (): void {
    $user = removeMakeUser();
    $contact = removeMakeContact($user, 'mine@example.com');
    removeMakeContact($user, 'other@example.com');

    app(RemoveContactAction::class)->handle($user, $contact);

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'CONTACT_UNCLAIMED'))
        ->firstOrFail();

    expect($audit->actor_id)->toBe($user->id)
        ->and($audit->is_system)->toBeFalse()
        ->and($audit->subject_type)->toBe('users')
        ->and($audit->subject_id)->toBe($user->id)
        ->and($audit->details['contact_id'])->toBe($contact->id);
});

it('refuses to remove the account last verified contact', function (): void {
    $user = removeMakeUser();
    $contact = removeMakeContact($user, 'last@example.com');
    removeMakeContact($user, 'unverified@example.com', verified: false);

    expect(fn () => app(RemoveContactAction::class)->handle($user, $contact))
        ->toThrow(ValidationException::class, 'You cannot remove your last verified contact.');

    expect(Audit::query()->count())->toBe(0)
        ->and($contact->fresh()->claiming_user_id)->toBe($user->id)
        ->and($contact->fresh()->verified_at)->not->toBeNull();
});

it('allows removing the last verified contact when a second verified contact exists', function (): void {
    $user = removeMakeUser();
    $contact = removeMakeContact($user, 'keep@example.com');
    removeMakeContact($user, 'spare@example.com');

    app(RemoveContactAction::class)->handle($user, $contact);

    expect($contact->fresh()->claiming_user_id)->toBeNull();
});

it('allows removing an unverified claim without the last-verified guard firing', function (): void {
    $user = removeMakeUser();
    $contact = removeMakeContact($user, 'pending@example.com', verified: false);
    removeMakeContact($user, 'verified@example.com');

    app(RemoveContactAction::class)->handle($user, $contact);

    expect($contact->fresh()->claiming_user_id)->toBeNull()
        ->and(Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'CONTACT_UNCLAIMED'))->count())->toBe(1);
});

it('refuses to remove a contact claimed by another user', function (): void {
    $owner = removeMakeUser();
    $other = removeMakeUser();
    $contact = removeMakeContact($owner, 'theirs@example.com');
    removeMakeContact($other, 'theirs-2@example.com');

    expect(fn () => app(RemoveContactAction::class)->handle($other, $contact))
        ->toThrow(ValidationException::class, 'You can only remove a contact claimed by your own account.');

    expect(Audit::query()->count())->toBe(0)
        ->and($contact->fresh()->claiming_user_id)->toBe($owner->id);
});

it('refuses to remove an unclaimed contact', function (): void {
    $user = removeMakeUser();
    $contact = Contact::create([
        'contact' => 'free@example.com',
        'kind' => 'EMAIL',
        'created_at' => now(),
    ]);

    expect(fn () => app(RemoveContactAction::class)->handle($user, $contact))
        ->toThrow(ValidationException::class);

    expect(Audit::query()->count())->toBe(0)
        ->and($contact->fresh()->claiming_user_id)->toBeNull();
});

it('shares the verified-contact guard with R1.12 and treats an unverified claim as non-blocking', function (): void {
    $guard = app(ContactRemovalGuard::class);
    $user = removeMakeUser();
    $verified = removeMakeContact($user, 'verified@example.com');
    $unverified = removeMakeContact($user, 'pending@example.com', verified: false);

    expect($guard->verifiedContactCount($user))->toBe(1)
        ->and($guard->leavesNoVerifiedContact($verified))->toBeTrue()
        ->and($guard->leavesNoVerifiedContact($unverified))->toBeFalse();
});
