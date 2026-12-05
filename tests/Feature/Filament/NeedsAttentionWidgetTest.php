<?php

use App\Enums\BsfStatus;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Audit\Pages\ListAudits;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\ListBsfVerified;
use App\Filament\Resources\Users\Accounts\Pages\ListAccounts;
use App\Filament\Widgets\AuditComplianceStatsWidget;
use App\Filament\Widgets\BloodServiceFacilitiesStatsWidget;
use App\Filament\Widgets\FacilityStatusWidget;
use App\Filament\Widgets\NeedsAttentionWidget;
use App\Filament\Widgets\UsersStatsWidget;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\BloodServiceFacility;
use App\Models\BsfStaffAccount;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\Profile;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| The app administrator's "needs attention" row: each card counts what the list it links to shows when it opens.
| A card is grey while its count is zero and red while there is something to do (R7.6).
*/

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();

    $admin = User::factory()->create(['status' => 'VERIFIED']);
    $adminId = (string) Str::uuid();
    AppAdminAccount::create(['id' => $adminId, 'user_id' => $admin->id, 'created_by' => $adminId, 'updated_by' => $adminId]);
    Contact::create(['contact' => 'admin@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $admin->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function unverifiedFacilityRow(string $name): BsfUnverified
{
    $facility = BloodServiceFacility::create(['full_name' => $name, 'display_name' => $name]);

    return BsfUnverified::create(['bsf_id' => $facility->getKey()]);
}

/** @return array<string, Stat> keyed by label */
function attentionCards(): array
{
    $stats = (new ReflectionMethod(NeedsAttentionWidget::class, 'getStats'))->invoke(new NeedsAttentionWidget);

    return collect($stats)->keyBy(fn ($stat): string => $stat->getLabel())->all();
}

it('shows every needs attention card in one group', function (): void {
    Livewire::test(NeedsAttentionWidget::class)
        ->call('$refresh')
        ->assertSee('Awaiting Activation')
        ->assertSee('No Contact')
        ->assertSee('Blocked Profiles')
        ->assertSee('Suspended Accounts')
        ->assertSee('Suspended Facilities')
        ->assertSee('Unverified Facilities')
        ->assertSee('Consent Withdrawn');
});

it('groups needs attention and the users, facilities and audit overview', function (): void {
    $html = Livewire::withoutLazyLoading()->test(Dashboard::class)->html();
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
    $xpath = new DOMXPath($document);

    $attention = $xpath->query('//*[@id="needs-attention"]')->item(0);
    $registry = $xpath->query('//*[@id="registry-audit"]')->item(0);

    expect($attention)->not->toBeNull();
    expect($registry)->not->toBeNull();

    expect($attention->textContent)->toContain(
        'Needs attention',
        'Awaiting Activation',
        'No Contact',
        'Blocked Profiles',
        'Suspended Accounts',
        'Suspended Facilities',
        'Unverified Facilities',
        'Consent Withdrawn',
    )->not->toContain('Total Users', 'Verified BSF', 'Audit activity');

    expect($registry->textContent)->toContain(
        'Users, facilities and audit',
        'Total Users',
        'Verified BSF',
        'Blood Banks',
        'Blood Stations',
        'Facility status',
        'Audit activity',
        'Recent audit events',
    )->not->toContain('Awaiting Activation', 'Suspended Accounts', 'Consent Withdrawn');

    expect($xpath->query('.//a[contains(@class, "fi-wi-stats-overview-stat")]', $attention)->length)->toBe(7);
    expect($xpath->query('.//nav[@aria-label="Facility status"]', $registry)->length)->toBe(1);
});

it('shows facility status counts in a linked detail list', function (): void {
    BsfVerified::factory()->create(['status' => BsfStatus::Suspended->value]);
    BsfVerified::factory()->create(['status' => BsfStatus::Active->value]);
    unverifiedFacilityRow('Waiting for verification');
    $promoted = unverifiedFacilityRow('Already verified');
    $promoted->update(['promoted_to_bsf_verified_id' => BsfVerified::factory()->create()->getKey(), 'promoted_at' => now()]);

    $details = (new ReflectionMethod(FacilityStatusWidget::class, 'getDetails'))->invoke(new FacilityStatusWidget);

    expect(array_map(fn ($detail): mixed => $detail->getValue(), $details))->toBe([1, 1]);

    $widget = Livewire::test(FacilityStatusWidget::class)
        ->assertSee('Suspended Facilities')
        ->assertSee('Unverified Facilities')
        ->assertSeeHtml('aria-label="Facility status"')
        ->assertDontSee('Quick actions');

    foreach ($details as $detail) {
        $widget->assertSeeHtml('href="'.e($detail->getUrl()).'"');
    }
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="UTF-8">'.$widget->html());
    $xpath = new DOMXPath($document);

    foreach ($details as $detail) {
        $rows = $xpath->query('//nav/a[@href="'.$detail->getUrl().'"]');
        expect($rows->length)->toBe(1);
        $row = $rows->item(0);
        expect($row->textContent)->toContain($detail->getLabel(), (string) $detail->getValue());
        expect($row->getAttribute('class'))->toContain('hover:no-underline', 'focus-visible:outline-2')->not->toContain('fi-link', 'fi-fdw');
        expect($row->hasAttribute('style'))->toBeFalse();
        expect($xpath->query('.//span[contains(@class, "text-gray-950") and contains(@class, "dark:text-white")]', $row)->length)->toBe(1);
        expect($xpath->query('.//svg[@aria-hidden="true"]', $row)->length)->toBe(1);
    }
    expect($details[0]->getUrl())->toBe(attentionCards()['Suspended Facilities']->getUrl());
    expect($details[1]->getUrl())->toBe(attentionCards()['Unverified Facilities']->getUrl());
});

it('places the browse chevrons in the breakdown headers with the correct destinations', function (): void {
    foreach ([UsersStatsWidget::class => ListAccounts::getUrl(), BloodServiceFacilitiesStatsWidget::class => BsfVerifiedResource::getUrl('index')] as $widget => $url) {
        $html = Livewire::test($widget)->html();
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new DOMXPath($document);

        expect($xpath->query('//header//a[@href="'.$url.'" and contains(@class, "fi-link")]')->length)->toBe(1);
        expect($xpath->query('//header//a[@href="'.$url.'"]//svg[preceding-sibling::span[normalize-space(.)="See more"]]')->length)->toBe(1);
        expect($xpath->query('//header//a//svg')->length)->toBe(1);
        expect($xpath->query('//header//a[@x-tooltip or @title]')->length)->toBe(0);
        expect($xpath->query('//header//a[@aria-label]')->length)->toBe(1);
        expect($xpath->query('//*[contains(@class, "fi-fdw-footer")]')->length)->toBe(0);
    }
});

it('keeps actionable stats linked in their dashboard layouts', function (string $widget, string $layout): void {
    Livewire::test($widget)
        ->assertSeeHtml($layout)
        ->assertSeeHtml('href=');
})->with([
    'needs attention' => [NeedsAttentionWidget::class, 'fi-wi-stats-overview'],
    'audit and compliance' => [AuditComplianceStatsWidget::class, 'fi-fdw-details'],
]);

it('counts each queue by the list\'s own tab, and tones a card by whether there is something to do', function (): void {
    // One person with an account and no contact; one with a sign-up link not yet used; one blocked.
    $noContact = User::factory()->create(['status' => 'UNVERIFIED']);
    $pending = User::factory()->create(['status' => 'UNVERIFIED', 'activation_pending' => true]);
    Contact::create(['kind' => 'EMAIL', 'contact' => 'pending@example.com', 'claiming_user_id' => $pending->id, 'user_claimed_at' => now(), 'created_at' => now()]);
    User::factory()->create(['profile_id' => Profile::factory()->create(['block_status' => 'BLOCKED'])->id]);

    // A suspended donor account and a suspended staff account, and two that are not.
    $holders = collect(range(1, 4))->map(fn (): User => User::factory()->create(['status' => 'VERIFIED']));
    DonorAccount::factory()->create(['id' => 'd1', 'user_id' => $holders[0]->id, 'active_status' => 'SUSPENDED']);
    DonorAccount::factory()->create(['id' => 'd2', 'user_id' => $holders[1]->id, 'active_status' => 'ACTIVE']);
    BsfStaffAccount::factory()->create(['id' => 's1', 'user_id' => $holders[2]->id, 'suspended' => '1']);
    BsfStaffAccount::factory()->create(['id' => 's2', 'user_id' => $holders[3]->id, 'suspended' => '0']);

    BsfVerified::factory()->create(['status' => 'DECOMMISSIONED']);
    BsfVerified::factory()->create(['status' => 'SUSPENDED']);
    BsfVerified::factory()->create(['status' => 'ACTIVE']);

    // Everyone else the factories made has a contact, so No Contact counts only the one left without on purpose.
    User::query()->whereNotIn('id', [$noContact->id])->whereDoesntHave('contacts')->get()
        ->each(fn (User $user) => Contact::create(['contact' => "holder{$user->id}@example.com", 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]));

    $cards = attentionCards();

    expect($cards['Awaiting Activation']->getValue())->toBe(1)
        ->and($cards['No Contact']->getValue())->toBe(1)
        ->and($cards['Blocked Profiles']->getValue())->toBe(1)
        ->and($cards['Suspended Accounts']->getValue())->toBe(2)
        ->and($cards['Suspended Facilities']->getValue())->toBe(1);

    // Nothing waiting: grey.
    expect($cards['Unverified Facilities']->getValue())->toBe(0)
        ->and($cards['Unverified Facilities']->getColor())->toBe('gray')
        ->and($cards['Consent Withdrawn']->getValue())->toBe(0)
        ->and($cards['Consent Withdrawn']->getColor())->toBe('gray');
});

it('counts a facility waiting to be verified until it is, and not one that already was (R3.2)', function (): void {
    $waiting = unverifiedFacilityRow('Waiting Station');
    $verifiedSince = unverifiedFacilityRow('Verified Since Station');
    $verifiedSince->update(['promoted_to_bsf_verified_id' => BsfVerified::factory()->create()->getKey(), 'promoted_at' => now()]);

    expect(attentionCards()['Unverified Facilities']->getValue())->toBe(1);

    $waiting->update(['promoted_to_bsf_verified_id' => BsfVerified::factory()->create()->getKey(), 'promoted_at' => now()]);

    expect(attentionCards()['Unverified Facilities']->getValue())->toBe(0);
});

it('counts only withdrawn live tracking consent, over the last 30 days, and not other privacy events', function (): void {
    $withdrawn = AuditActionType::query()->where('code', 'LIVE_TRACKING_CONSENT_WITHDRAWN')->firstOrFail();
    $accepted = AuditActionType::query()->where('code', 'TERMS_ACCEPTED')->firstOrFail();

    Audit::create(['action_id' => $withdrawn->id, 'created_at' => now()->subDays(2)]);
    Audit::create(['action_id' => $withdrawn->id, 'created_at' => now()->subDays(45)]);
    // Accepting the Terms is a privacy event too, but not a withdrawal.
    Audit::create(['action_id' => $accepted->id, 'created_at' => now()]);

    $stats = attentionCards();

    expect($stats['Consent Withdrawn']->getValue())->toBe(1);
});

it('links each card to the list filtered to exactly what it counted', function (): void {
    $withdrawn = AuditActionType::query()->where('code', 'LIVE_TRACKING_CONSENT_WITHDRAWN')->firstOrFail();
    Audit::create(['action_id' => $withdrawn->id, 'created_at' => now()->subDays(2)]);
    Audit::create(['action_id' => $withdrawn->id, 'created_at' => now()->subDays(45)]);
    Audit::create(['action_id' => AuditActionType::query()->where('code', 'TERMS_ACCEPTED')->firstOrFail()->id, 'created_at' => now()]);

    BsfVerified::factory()->create(['status' => BsfStatus::Suspended->value]);
    BsfVerified::factory()->create(['status' => BsfStatus::Active->value]);

    $suspended = User::factory()->create(['status' => 'VERIFIED']);
    DonorAccount::factory()->create(['id' => 'dx', 'user_id' => $suspended->id, 'active_status' => 'SUSPENDED']);
    Contact::create(['contact' => 'suspended@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $suspended->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

    $cards = attentionCards();

    // The facilities list, opened on the card's link, shows the facilities counted.
    Livewire::withQueryParams(['filters' => ['status' => ['value' => BsfStatus::Suspended->value]]])
        ->test(ListBsfVerified::class)
        ->assertCountTableRecords($cards['Suspended Facilities']->getValue());

    // The audit list, opened on the card's link, shows the events counted.
    $withdrawal = $cards['Consent Withdrawn'];
    parse_str((string) parse_url($withdrawal->getUrl(), PHP_URL_QUERY), $query);
    Livewire::withQueryParams($query)->test(ListAudits::class)->assertCountTableRecords($withdrawal->getValue());

    // The Users list on the Suspended tab shows the accounts counted.
    Livewire::test(ListAccounts::class)->set('activeTab', 'suspended')->assertCountTableRecords($cards['Suspended Accounts']->getValue());
});
