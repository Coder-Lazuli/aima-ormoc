<?php

use App\Enums\AccountRole;
use App\Enums\NotificationCategory;
use App\Filament\Pages\Auth\AccountSettings;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\NotificationType;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();
});
function myContactsMakeUser(): User
{
    return User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
}

function myContactsMakeContact(User $user, string $value, bool $verified = true): Contact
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

it('renders the account settings page listing only the signed-in user own contacts', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $user = myContactsMakeUser();
    $mine = myContactsMakeContact($user, 'mine@example.com');
    $phone = myContactsMakeContact($user, '09171234567');
    myContactsMakeContact(myContactsMakeUser(), 'someone-else@example.com');

    Auth::login($user);

    Livewire::test(AccountSettings::class)
        ->assertOk()
        ->assertSee('Account Settings')
        ->assertSee('Profile information')
        ->assertSee('Contact information')
        ->assertSee('Security')
        ->assertSee('Contacts')
        ->assertSee($mine->contact)
        ->assertSee($phone->contact)
        ->assertDontSee('someone-else@example.com');
});

it('removes a contact from the account settings page and records the audit as the user', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $user = myContactsMakeUser();
    $contact = myContactsMakeContact($user, 'remove@example.com');
    myContactsMakeContact($user, 'keep@example.com');

    Auth::login($user);

    Livewire::test(AccountSettings::class)
        ->callAction("remove-contact-{$contact->id}")
        ->assertHasNoActionErrors();

    expect($contact->fresh()->claiming_user_id)->toBeNull()
        ->and($contact->fresh()->verified_at)->toBeNull();

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'CONTACT_UNCLAIMED'))
        ->firstOrFail();

    expect($audit->actor_id)->toBe($user->id)
        ->and($audit->subject_id)->toBe($user->id);
});

it('keeps the remove action on removable contacts but blocks the last verified contact', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $user = myContactsMakeUser();
    $last = myContactsMakeContact($user, 'last@example.com');
    $unverified = myContactsMakeContact($user, 'unverified@example.com', verified: false);

    Auth::login($user);

    Livewire::test(AccountSettings::class)
        ->assertSee('Unverified')
        ->callAction("remove-contact-{$unverified->id}")
        ->assertHasNoActionErrors();

    expect($unverified->fresh()->claiming_user_id)->toBeNull();

    // The last verified contact may never be removed: its action is disabled, with the reason on hover (B92).
    Livewire::test(AccountSettings::class)
        ->assertActionDisabledWithReason("remove-contact-{$last->id}");

    expect($last->fresh()->claiming_user_id)->toBe($user->id)
        ->and($last->fresh()->verified_at)->not->toBeNull();
});

it('lets a user turn contact-channel delivery off from account settings (R6.1-EX3)', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $user = myContactsMakeUser();
    $contact = myContactsMakeContact($user, 'mute-me@example.com');
    $contact->update(['notify' => true]);

    Auth::login($user);

    // The control must exist on the page, not merely be addressable by name:
    // a registered-but-unattached action renders no button, which is how the
    // gate was correct in code while unreachable by the user it governs.
    Livewire::test(AccountSettings::class)
        ->assertActionVisible("toggle-notify-{$contact->id}")
        ->callAction("toggle-notify-{$contact->id}")
        ->assertHasNoActionErrors();

    // And the flip has to be what the delivery gate actually reads.
    expect($contact->fresh()->notify)->toBeFalse()
        ->and(app(NotificationService::class)->canAttemptContactDelivery(
            NotificationType::firstOrCreate(
                ['code' => 'MUTE_PROBE'],
                ['category' => NotificationCategory::Operational, 'description' => 'probe', 'active' => true],
            ),
            $user,
            AccountRole::Donor,
        ))->toBeFalse();

    Livewire::test(AccountSettings::class)
        ->callAction("toggle-notify-{$contact->id}")
        ->assertHasNoActionErrors();

    expect($contact->fresh()->notify)->toBeTrue();
});

it('offers the toggle only on the signed-in user own contacts', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $user = myContactsMakeUser();
    $mine = myContactsMakeContact($user, 'mine-mute@example.com');
    $theirs = myContactsMakeContact(myContactsMakeUser(), 'theirs-mute@example.com');

    Auth::login($user);

    Livewire::test(AccountSettings::class)
        ->assertActionVisible("toggle-notify-{$mine->id}")
        ->assertActionDoesNotExist("toggle-notify-{$theirs->id}");
});

it('shows the empty state when the user has no contacts', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $user = myContactsMakeUser();

    Auth::login($user);

    Livewire::test(AccountSettings::class)
        ->assertOk()
        ->assertSee('No contacts on file');
});
