<?php

use App\Filament\Donor\Pages\AccountContacts;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Livewire\Livewire;
use Tests\Support\DonorRequestTestSupport as RequestFixtures;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
});

it('groups donor settings on Account, with Notifications and Security as the other tabs', function (): void {
    $user = contactsPageDonor();
    $this->actingAs($user, 'donor');

    Livewire::test(AccountContacts::class)
        ->assertSeeInOrder(['Personal information', 'Contacts', 'Location sharing', 'Deactivate donor access'])
        ->assertSee('Security')
        ->assertDontSee('Account & contacts')
        ->assertDontSee('/donor/location-consent')
        ->assertDontSee('/donor/donor-access');
});

it('redirects the former privacy and donor access pages to Account', function (string $path): void {
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', 'feed-device-'.$user->id)
        ->get($path)
        ->assertRedirect(AccountContacts::getUrl(panel: 'donor'));
})->with(['/donor/location-consent', '/donor/donor-access']);

function contactsPageDonor(): User
{
    $user = User::factory()->create([
        'require_pw_change' => false,
        'termsconditions_consented' => true,
    ]);
    DonorAccount::factory()->create(['user_id' => $user->id]);

    return $user;
}

it('puts read-only personal information before contacts without duplicate summaries', function (): void {
    $user = contactsPageDonor();
    $contact = Contact::factory()->claimedBy($user->id)->create(['notify' => true]);
    $this->actingAs($user, 'donor');

    $page = Livewire::test(AccountContacts::class)
        ->assertSeeInOrder(['Personal information', 'Full name', 'Recorded address', 'Contacts', $contact->contact])
        ->assertSee('ask blood-bank staff or the DPO')
        ->assertDontSee('Profile information')
        ->assertDontSee('Account verified on');

    expect(substr_count(strip_tags($page->html()), 'Full name'))->toBe(1);
    expect(substr_count(strip_tags($page->html()), $contact->contact))->toBe(1);
});

it('groups each contact with its own delivery state and controls', function (): void {
    $user = contactsPageDonor();
    $email = Contact::factory()->claimedBy($user->id)->create(['notify' => true, 'created_at' => now()->subDay()]);
    $phone = Contact::factory()->phoneNumber()->claimedBy($user->id)->create(['verified_at' => null, 'notify' => false]);
    $other = Contact::factory()->claimedBy(User::factory()->create()->id)->create();
    $this->actingAs($user, 'donor');

    $page = Livewire::test(AccountContacts::class)
        ->assertSeeInOrder([$email->contact, 'Email delivery', 'On'])
        ->assertSeeInOrder([$phone->contact, 'SMS delivery', 'Off'])
        ->assertDontSee('Verified')
        ->assertDontSee('Unverified')
        ->assertSee('Keep at least one verified contact')
        ->assertSee('Security notices about your account always arrive')
        ->assertSee('in-app notifications stay on')
        ->assertDontSee($other->contact)
        ->assertActionDisabledWithReason("remove-contact-{$email->id}")
        ->assertActionDoesNotExist("toggle-notify-{$other->id}");

    // The verified contact renders the green check icon instead of the kind icon.
    expect($page->html())->toContain('fi-color-success');
});

it('refreshes the list and protects the remaining verified contact immediately after removal (R1.11)', function (): void {
    $user = contactsPageDonor();
    $remove = Contact::factory()->claimedBy($user->id)->create();
    $keep = Contact::factory()->claimedBy($user->id)->create();
    $this->actingAs($user, 'donor');

    Livewire::test(AccountContacts::class)
        ->set('locationSharing', true)
        ->callMountedAction()
        ->callAction("remove-contact-{$remove->id}")
        ->assertHasNoActionErrors()
        ->assertDontSee($remove->contact)
        ->assertSee($keep->contact)
        ->assertSee('Keep at least one verified contact')
        ->assertSet('locationSharing', true)
        ->assertActionDisabledWithReason("remove-contact-{$keep->id}")
        ->assertNotified('Contact removed');

    expect($remove->fresh()->claiming_user_id)->toBeNull();
    expect(Audit::query()->where('actor_id', $user->id)
        ->whereHas('action', fn ($query) => $query->where('code', 'CONTACT_UNCLAIMED'))->exists())->toBeTrue();
});

it('saves delivery preferences without promising delivery to an unverified contact (R6.1)', function (): void {
    $user = contactsPageDonor();
    Contact::factory()->claimedBy($user->id)->create();
    $contact = Contact::factory()->phoneNumber()->claimedBy($user->id)->create(['verified_at' => null, 'notify' => false]);
    $this->actingAs($user, 'donor');

    Livewire::test(AccountContacts::class)
        ->callAction("toggle-notify-{$contact->id}")
        ->assertHasNoActionErrors()
        ->assertSee('Verification is required before messages can be sent')
        ->assertNotified(Notification::make()->success()->title('Delivery preference saved')
            ->body("Delivery is on for {$contact->contact}. Verification is required before messages can be sent."));

    expect($contact->fresh()->notify)->toBeTrue();

    Livewire::test(AccountContacts::class)
        ->callAction("toggle-notify-{$contact->id}")
        ->assertHasNoActionErrors()
        ->assertSee('Verification is required before messages can be sent')
        ->assertSee('Off');

    expect($contact->fresh()->notify)->toBeFalse();
});

it('explains an empty contact list', function (): void {
    $user = contactsPageDonor();
    $this->actingAs($user, 'donor');

    Livewire::test(AccountContacts::class)
        ->assertSee('No contacts linked to your account')
        ->assertSee('Ask blood-bank staff for help with your contacts');
});
