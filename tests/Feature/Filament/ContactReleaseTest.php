<?php

use App\Actions\ReleaseContactAction;
use App\Enums\AccountRole;
use App\Filament\Resources\Users\Accounts\Pages\ViewAccount;
use App\Jobs\DeliverNotificationContact;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\User;
use App\Services\Access\ManageableAccounts;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    $admin = User::factory()->withAppAdmin()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});
function makeUser(): User
{
    return User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
}

function makeVerifiedContact(User $user, string $value, string $kind = 'EMAIL'): Contact
{
    return Contact::create([
        'contact' => $value,
        'kind' => $kind,
        'claiming_user_id' => $user->id,
        'user_claimed_at' => now(),
        'verified_at' => now(),
        'created_at' => now(),
    ]);
}

it('releases a claimed contact so it can be reclaimed (R1.12)', function (): void {
    $user = makeUser();
    $contact = makeVerifiedContact($user, 'old@example.com');
    makeVerifiedContact($user, 'second@example.com');

    app(ReleaseContactAction::class)->handle($contact, 'recycled');

    expect($contact->fresh()->claiming_user_id)->toBeNull()
        ->and($contact->fresh()->verified_at)->toBeNull();

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'CONTACT_RELEASED'))
        ->firstOrFail();

    $notification = Notification::query()->firstOrFail();

    expect($audit->subject_type)->toBe('users')
        ->and($audit->subject_id)->toBe($user->id)
        ->and($audit->details['reason'])->toBe('recycled')
        ->and($audit->details['left_unverified'])->toBeFalse()
        ->and($notification->type()->is(NotificationType::where('code', 'CONTACT_RELEASED')->first()))->toBeTrue()
        ->and($notification->notification)->toMatchArray([
            'contact_id' => $contact->id,
            'reason' => 'recycled',
        ])
        ->and(NotificationAudience::query()->where('notification_id', $notification->id)->value('role'))->toBe(AccountRole::All)
        ->and(NotificationAudience::query()->where('user_id', $user->id)->count())->toBe(1);
    Queue::assertPushed(
        DeliverNotificationContact::class,
        fn (DeliverNotificationContact $job): bool => $job->notificationId === $notification->id
            && $job->userId === $user->id
            && $job->afterCommit,
    );
});

it('does not notify when a released contact has no affected user', function (): void {
    $contact = Contact::create([
        'contact' => 'unclaimed@example.com',
        'kind' => 'EMAIL',
        'created_at' => now(),
    ]);

    app(ReleaseContactAction::class)->handle($contact, 'mistake');

    expect(Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'CONTACT_RELEASED'))->exists())->toBeTrue()
        ->and(Notification::query()->count())->toBe(0);
});

it('revokes a person\'s last verified contact without a replacement and puts them back to unverified (R1.12, R1.5)', function (): void {
    $user = makeUser();
    $user->forceFill(['status' => 'VERIFIED', 'verified_at' => now()])->save();
    $contact = makeVerifiedContact($user, 'last@example.com');

    app(ReleaseContactAction::class)->handle($contact, 'recycled');

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'CONTACT_RELEASED'))->firstOrFail();

    expect($contact->fresh()->claiming_user_id)->toBeNull()
        ->and($user->fresh()->status->value)->toBe('UNVERIFIED')
        ->and($user->fresh()->verified_at)->toBeNull()
        ->and($audit->details['left_unverified'])->toBeTrue()
        // They now show up where staff look for people who need a contact.
        ->and($user->contacts()->doesntExist())->toBeTrue();
});

it('keeps a person verified when they still have another verified contact (R1.12)', function (): void {
    $user = makeUser();
    $user->forceFill(['status' => 'VERIFIED', 'verified_at' => now()])->save();
    $contact = makeVerifiedContact($user, 'first@example.com');
    makeVerifiedContact($user, 'second@example.com');

    app(ReleaseContactAction::class)->handle($contact, 'dispute');

    expect($user->fresh()->status->value)->toBe('VERIFIED');
});

it('refuses an invalid reason (R1.12)', function (): void {
    $contact = makeVerifiedContact(makeUser(), 'x@example.com');

    expect(fn () => app(ReleaseContactAction::class)->handle($contact, 'because'))->toThrow(ValidationException::class);
    expect(Audit::query()->count())->toBe(0);
});

it('lets an app admin revoke an unverified contact for a mistake, and tells nobody (R1.12)', function (): void {
    $actor = User::factory()->withAppAdmin()->create();
    $user = makeUser();
    $contact = Contact::create(['contact' => 'typo@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);

    app(ReleaseContactAction::class)->handle($contact, 'mistake', $actor);

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'CONTACT_RELEASED'))->firstOrFail();

    expect($contact->fresh()->claiming_user_id)->toBeNull()
        ->and($audit->details['was_verified'])->toBeFalse()
        ->and($audit->actor_id)->toBe($actor->id)
        ->and(Notification::query()->count())->toBe(0);
});

it('keeps revoking, verified or not, with app admins and leaves staff to replace (R1.12, R1.19)', function (): void {
    $facility = BsfVerified::factory()->create(['kind' => 'BLOOD_BANK', 'status' => 'ACTIVE'])->fresh();
    $staff = User::factory()->create();
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $staff->id, 'bsf_verified_id' => $facility->id, 'role' => 'ADMINISTRATOR', 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);
    $staff = $staff->fresh();

    $donor = makeUser();
    DonorAccount::factory()->create(['user_id' => $donor->id]);
    $verified = makeVerifiedContact($donor, 'verified@example.com');
    $unverified = Contact::create(['contact' => 'unv@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $donor->id, 'user_claimed_at' => now(), 'created_at' => now()]);

    expect(fn () => app(ReleaseContactAction::class)->handle($verified, 'recycled', $staff))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ReleaseContactAction::class)->handle($unverified, 'mistake', $staff))->toThrow(AuthorizationException::class);

    expect($verified->fresh()->claiming_user_id)->toBe($donor->id)
        ->and($unverified->fresh()->claiming_user_id)->toBe($donor->id);
});

it('fits the reason to what was proven about the contact (R1.12)', function (): void {
    $admin = User::factory()->withAppAdmin()->create();
    $user = makeUser();
    $verified = makeVerifiedContact($user, 'v@example.com');
    $unverified = Contact::create(['contact' => 'u@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);

    expect(fn () => app(ReleaseContactAction::class)->handle($verified, 'mistake', $admin))->toThrow(ValidationException::class)
        ->and(fn () => app(ReleaseContactAction::class)->handle($unverified, 'recycled', $admin))->toThrow(ValidationException::class);

    app(ReleaseContactAction::class)->handle($unverified, 'dispute', $admin);

    expect($unverified->fresh()->claiming_user_id)->toBeNull();
});

it('revokes either kind of contact through the one Revoke contact modal on the details page (R1.12)', function (): void {
    $admin = User::factory()->withAppAdmin()->create();
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $user = makeUser();
    $verified = makeVerifiedContact($user, 'v2@example.com');
    $unverified = Contact::create(['contact' => 'typo2@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);
    $action = fn (Contact $contact): TestAction => TestAction::make('revokeContact')->schemaComponent('contacts.contact_rows.'.$contact->id.'.contactActions', schema: 'infolist');

    Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->assertActionVisible($action($unverified))
        ->callAction($action($unverified), ['contact_id' => $verified->id, 'reason' => 'mistake'])
        ->assertHasNoActionErrors();

    expect($unverified->fresh()->claiming_user_id)->toBeNull();

    $page = Livewire::test(ViewAccount::class, ['record' => $user->profile_id])
        ->mountAction($action($verified))
        ->assertSchemaComponentDoesNotExist('contact_id', 'mountedActionSchema0');

    expect($page->instance()->getMountedAction()->getModalDescription())->toContain('last verified contact');

    $page
        ->setActionData(['reason' => 'recycled'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($verified->fresh()->claiming_user_id)->toBeNull();
});

it('does not offer Revoke contact to staff (R1.18)', function (): void {
    $facility = BsfVerified::factory()->create(['kind' => 'BLOOD_BANK', 'status' => 'ACTIVE'])->fresh();
    $rules = app(ManageableAccounts::class);
    $staff = User::factory()->create();
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $staff->id, 'bsf_verified_id' => $facility->id, 'role' => 'ADMINISTRATOR', 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);

    expect($rules->canRevokeContact($staff->fresh()))->toBeFalse()
        ->and($rules->canRevokeContact(User::factory()->withAppAdmin()->create()))->toBeTrue();
});
