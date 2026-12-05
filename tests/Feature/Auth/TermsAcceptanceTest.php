<?php

use App\Filament\Auth\AcceptTerms;
use App\Jobs\DeliverNotificationContact;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\Notification;
use App\Models\User;
use App\Models\UserTrustedDevice;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    Cache::flush();
});

function makeTermsAdmin(bool $consented = false, bool $requireChange = true): User
{
    $user = User::factory()->withAppAdmin()->create([
        'password' => bcrypt('password'),
        'require_pw_change' => $requireChange,
        'termsconditions_consented' => $consented,
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
    ]);

    return $user->fresh();
}

function trustTermsDevice(User $user): string
{
    $deviceId = (string) Str::uuid();

    UserTrustedDevice::create([
        'user_id' => $user->id,
        'device_id' => $deviceId,
        'platform' => 'WEB',
        'label' => 'Chrome on Windows',
        'trusted_at' => now(),
        'last_logged_in_at' => now(),
    ]);

    return $deviceId;
}

it('redirects an admin who has not consented to the terms page before the password gate', function (): void {
    $admin = makeTermsAdmin(consented: false, requireChange: true);
    $deviceId = trustTermsDevice($admin);

    Auth::login($admin);

    $this->withCookie('device_id', $deviceId)
        ->get('/admin')
        ->assertRedirect(url('/admin/accept-terms'));
});

it('lets a consented admin through to the password gate', function (): void {
    $admin = makeTermsAdmin(consented: true, requireChange: true);
    $deviceId = trustTermsDevice($admin);

    Auth::login($admin);

    $this->withCookie('device_id', $deviceId)
        ->get('/admin/profile')
        ->assertOk();
});

it('renders a responsive terms document and sticky consent bar with the disabled submit gate', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = makeTermsAdmin(consented: false, requireChange: true);

    Auth::login($admin);

    $page = Livewire::test(AcceptTerms::class)
        ->assertSeeHtml('terms-consent__document fi-prose rounded-lg border border-gray-200 bg-white p-6')
        ->assertSeeHtml('dark:border-gray-700 dark:bg-gray-900 max-sm:rounded-b-none max-sm:border-b-0 max-sm:p-4')
        ->assertSeeHtml('terms-consent__actions sticky bottom-0 z-10')
        ->assertSeeHtml('max-sm:flex-col max-sm:items-stretch max-sm:rounded-t-none')
        ->assertSeeHtml('[html:has(&)]:motion-reduce:scroll-auto');

    $html = new DOMDocument;
    @$html->loadHTML($page->html());
    $button = $html->getElementById('acceptTermsContinue');

    expect($button)->not->toBeNull();
    expect($button->getAttribute('form'))->toBe('acceptTermsForm');
    expect($button->hasAttribute('disabled'))->toBeTrue();
    expect($button->getAttribute('class'))->toContain('enabled:bg-(--primary-500)');
    expect($html->getElementById('acceptTermsCheckbox'))->not->toBeNull();
});

it('accepts the terms, enables contact notify, audits, and continues to the forced password change', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = makeTermsAdmin(consented: false, requireChange: true);

    $contact = Contact::factory()->create([
        'claiming_user_id' => $admin->id,
        'verified_at' => now(),
        'notify' => false,
    ]);

    Auth::login($admin);

    Livewire::test(AcceptTerms::class)
        ->set('data.accepted', true)
        ->call('accept')
        ->assertHasNoErrors()
        ->assertRedirect(url('/admin/profile'));

    expect($admin->fresh()->termsconditions_consented)->toBeTrue()
        ->and($contact->fresh()->notify)->toBeTrue()
        ->and(Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'TERMS_ACCEPTED'))->exists())->toBeTrue()
        ->and(Notification::query()->count())->toBe(0);
});

it('records the acceptance once when Continue is pressed twice (R1.15)', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = makeTermsAdmin(consented: false, requireChange: false);

    Auth::login($admin);

    Livewire::test(AcceptTerms::class)
        ->set('data.accepted', true)
        ->call('accept')
        ->call('accept')
        ->assertHasNoErrors()
        ->assertRedirect(url('/admin'));

    expect(Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'TERMS_ACCEPTED'))->count())->toBe(1);
});

it('goes to the dashboard after accepting when no password change is required', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = makeTermsAdmin(consented: false, requireChange: false);

    Auth::login($admin);

    Livewire::test(AcceptTerms::class)
        ->set('data.accepted', true)
        ->call('accept')
        ->assertHasNoErrors()
        ->assertRedirect(url('/admin'));

    expect($admin->fresh()->termsconditions_consented)->toBeTrue();
});

it('refuses to continue without the checkbox', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = makeTermsAdmin(consented: false, requireChange: true);

    Auth::login($admin);

    Livewire::test(AcceptTerms::class)
        ->call('accept')
        ->assertHasFormErrors(['accepted']);

    expect($admin->fresh()->termsconditions_consented)->toBeFalse();
});
