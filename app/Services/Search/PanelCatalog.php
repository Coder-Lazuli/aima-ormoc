<?php

namespace App\Services\Search;

use App\Filament\Facility\Pages\RegisterAccount as RegisterFacilityAccount;
use App\Filament\Facility\Resources\Batches\BatchResource;
use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Filament\Facility\Resources\DonationAttempts\Pages\RecordDonationAttempt;
use App\Filament\Facility\Resources\FacilityPersonnel\FacilityPersonnelResource;
use App\Filament\Facility\Resources\Patients\PatientResource;
use App\Filament\Facility\Resources\Physicians\PhysicianResource;
use App\Filament\Facility\Resources\Unverified\FacilityUnverifiedResource;
use App\Filament\Notifications\NotificationFeed;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Filament\Resources\Users\Accounts\AccountResource;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;

/**
 * R8.3 (drafted, B171): what the header search can offer without asking the server: the panel's pages, by the words of the sidebar (a
 * group and an item, "Blood Requests › Network Requests"), the facility profile, the thresholds, the account settings, and the actions
 * that make something ("Add external units", "Record blood request"). It is built on each page load for the signed-in person, from the
 * navigation Filament already filters by access and from each action's own `canCreate`, so it holds only what the sidebar or the page
 * itself would offer them. The box matches it in the browser, where "add", "create", "record", "register" and "new" are one word.
 *
 * Each entry is `group` (actions or pages), `title`, `subtitle`, `url` and `icon` (a key into `icons`).
 */
final class PanelCatalog
{
    /** @var list<array{group: string, title: string, subtitle: string, url: string, icon: string}> */
    private array $entries = [];

    /** @var array<string, string|BackedEnum|Htmlable|null> */
    private array $icons = [];

    /**
     * @return array{entries: list<array{group: string, title: string, subtitle: string, url: string, icon: string}>, icons: array<string, string|BackedEnum|Htmlable|null>}
     */
    public static function facility(): array
    {
        $catalog = new self;

        $catalog->action('Add external units', BloodUnitResource::canCreate(), fn (): string => BloodUnitResource::getUrl('create'), 'Blood Units');
        $catalog->action('Record blood request', BloodRequestResource::canCreate(), fn (): string => BloodRequestResource::getUrl('create'), 'Blood Requests');
        $catalog->action('Create new batch', BatchResource::canViewAny(), fn (): string => BatchResource::getUrl('create'), 'Blood Units');
        $catalog->action('Create blood drive', BloodDriveResource::canCreate(), fn (): string => BloodDriveResource::getUrl('create'), 'Blood drives');
        $catalog->action('Record donation attempt', DonationAttemptResource::canCreate(), fn (): string => RecordDonationAttempt::getUrl(), 'Donors');
        $catalog->action('Add a patient', PatientResource::canCreate(), fn (): string => PatientResource::getUrl('index', ['action' => 'add']), 'Other People');
        $catalog->action('Add a physician', PhysicianResource::canCreate(), fn (): string => PhysicianResource::getUrl('index', ['action' => 'add']), 'Other People');
        $catalog->action('Add a person', FacilityPersonnelResource::canCreate(), fn (): string => FacilityPersonnelResource::getUrl('index', ['action' => 'add']), 'Other People');
        $catalog->action('Register account', RegisterFacilityAccount::canAccess(), fn (): string => RegisterFacilityAccount::getUrl(), 'Users');
        $catalog->action('Add unverified facility', FacilityUnverifiedResource::canCreate(), fn (): string => FacilityUnverifiedResource::getUrl('create'), 'Unverified facilities');

        return $catalog->withPages();
    }

    /**
     * @return array{entries: list<array{group: string, title: string, subtitle: string, url: string, icon: string}>, icons: array<string, string|BackedEnum|Htmlable|null>}
     */
    public static function admin(): array
    {
        $catalog = new self;

        $catalog->action('Add User', AccountResource::canCreate(), fn (): string => AccountResource::getUrl('create'), 'Users');
        $catalog->action('Register facility', BsfVerifiedResource::canCreate(), fn (): string => BsfVerifiedResource::getUrl('create'), 'Facilities');

        return $catalog->withPages();
    }

    /** An action that makes something, offered only when the person may do it now. */
    private function action(string $title, bool $allowed, callable $url, string $where): void
    {
        if (! $allowed) {
            return;
        }

        $this->add('actions', $title, $where, $url(), Heroicon::OutlinedPlus);
    }

    /**
     * The panel's navigation (each group's items, and the items outside a group), the tenant menu (facility profile, scarcity thresholds,
     * unverified facilities), the account settings and the notifications page.
     *
     * @return array{entries: list<array{group: string, title: string, subtitle: string, url: string, icon: string}>, icons: array<string, string|BackedEnum|Htmlable|null>}
     */
    private function withPages(): array
    {
        foreach (Filament::getNavigation() as $group) {
            $label = $group instanceof NavigationGroup ? (string) $group->getLabel() : '';

            foreach ($group instanceof NavigationGroup ? $group->getItems() : [$group] as $item) {
                $this->page($item, $label);
            }
        }

        foreach (Filament::hasTenancy() ? Filament::getTenantMenuItems() : [] as $item) {
            if ($item instanceof Action && $item->isVisible()) {
                $this->add('pages', (string) $item->getLabel(), '', (string) $item->getUrl(), $item->getIcon());
            }
        }

        $this->add('pages', 'Account settings', '', (string) Filament::getProfileUrl(), Heroicon::OutlinedUserCircle);

        $feed = collect(Filament::getCurrentPanel()?->getPages() ?? [])->first(fn (string $page): bool => is_subclass_of($page, NotificationFeed::class));

        if ($feed !== null) {
            $this->add('pages', 'Notifications', '', $feed::getUrl(), Heroicon::OutlinedBell);
        }

        // The icons of the two groups, for the box's rail, beside each entry's own.
        return ['entries' => $this->entries, 'icons' => [...$this->icons, 'actions' => Heroicon::OutlinedPlus, 'pages' => Heroicon::OutlinedRectangleStack]];
    }

    private function page(mixed $item, string $group): void
    {
        if (! $item instanceof NavigationItem || ! $item->isVisible()) {
            return;
        }

        $url = $item->getUrl();

        if ($url !== null && $url !== '') {
            $this->add('pages', $item->getLabel(), $group, $url, $item->getIcon());
        }

        foreach ($item->getChildItems() as $child) {
            $this->page($child, $group === '' ? $item->getLabel() : $group.' › '.$item->getLabel());
        }
    }

    private function add(string $group, string $title, string $subtitle, string $url, string|BackedEnum|Htmlable|null $icon): void
    {
        if ($title === '' || $url === '' || Arr::first($this->entries, fn (array $entry): bool => $entry['url'] === $url && $entry['group'] === $group) !== null) {
            return;
        }

        $key = $group.'-'.count($this->entries);

        $this->icons[$key] = $icon;
        $this->entries[] = ['group' => $group, 'title' => $title, 'subtitle' => $subtitle, 'url' => $url, 'icon' => $key];
    }
}
