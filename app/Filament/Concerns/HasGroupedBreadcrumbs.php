<?php

namespace App\Filament\Concerns;

use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Pages\ViewRecord;

/**
 * The one breadcrumb rule for every page of the admin and facility panels: the sidebar group, then
 * the sidebar item, then the record or page under it.
 *
 *   Donors > Donor directory > Maria Cruz
 *   Donors > Blocked
 *   Users > Maria Cruz                (the group has the item's name, so it is said once)
 *   Other Personnel                   (an item with no group starts at itself)
 *
 * Filament's own trail starts at the resource's plural model label and ends with a "List" or "View"
 * crumb; both are replaced here, so the trail names things the way the sidebar does. The group is
 * plain text: it is not a page. A page that sits under another page (Register account under Users)
 * says so by overriding parentBreadcrumbs().
 */
trait HasGroupedBreadcrumbs
{
    /**
     * @return array<int|string, string>
     */
    public function getBreadcrumbs(): array
    {
        return is_subclass_of(static::class, ResourcePage::class)
            ? $this->resourceTrail()
            : $this->standaloneTrail();
    }

    /**
     * Crumbs that come before this page's own, for a page that is not in the sidebar. Return the
     * parent's trail, such as [AccountResource::getUrl() => 'Users'].
     *
     * @return array<int|string, string>|null
     */
    protected function parentBreadcrumbs(): ?array
    {
        return null;
    }

    /**
     * The record a page works on, for a page that is not the record's own (a wizard opened from it): its crumb,
     * named by its short code and linking back to it, goes between the list and the page.
     *
     * @return array<string, string>|null
     */
    protected function recordBreadcrumb(): ?array
    {
        return null;
    }

    /**
     * @return array<int|string, string>
     */
    private function resourceTrail(): array
    {
        $resource = static::getResource();

        // A page whose resource has no list of its own (Batches is the list of the sender's and the receiver's pages): it
        // says where it sits, the record it belongs to if it is not the record's own page, then its title.
        if (! $this->hasResourceBreadcrumbs()) {
            return [...($this->parentBreadcrumbs() ?? []), ...($this->recordBreadcrumb() ?? []), (string) $this->getTitle()];
        }

        $trail = parent::getBreadcrumbs();

        // Filament's first crumb is the resource's list; the rest is the record, then the page.
        $listUrl = array_key_first($trail);
        array_shift($trail);

        // A list or a record's page ends on the record or the list itself, not on "List" or "View". A
        // custom page that is the resource's list says its own title, which repeats the item.
        $isList = (($resource::getPages()['index'] ?? null)?->getPage() === static::class);

        if ($isList || is_subclass_of(static::class, ListRecords::class) || is_subclass_of(static::class, ViewRecord::class)) {
            array_pop($trail);
        }

        // A resource with no record title has no record crumb of Filament's own: name the record here.
        if ($trail === [] && is_subclass_of(static::class, ViewRecord::class) && method_exists($resource, 'breadcrumbRecordTitle')) {
            $trail = [$resource::breadcrumbRecordTitle($this->getRecord())];
        }

        $record = $this->recordBreadcrumb();

        if ($record !== null && $trail !== []) {
            $trail = [...array_slice($trail, 0, -1, true), ...$record, ...array_slice($trail, -1, 1, true)];
        }

        return [
            ...self::groupCrumb($resource::getNavigationGroup(), (string) $resource::getNavigationLabel()),
            $listUrl => (string) $resource::getNavigationLabel(),
            ...$trail,
        ];
    }

    /**
     * @return array<int|string, string>
     */
    private function standaloneTrail(): array
    {
        $parent = $this->parentBreadcrumbs();

        // A page in the sidebar: its group, then itself. One that is not: where it sits, then its title.
        if ($parent === null && static::shouldRegisterNavigation()) {
            $label = (string) static::getNavigationLabel();

            return [...self::groupCrumb(static::getNavigationGroup(), $label), static::getUrl() => $label];
        }

        return [...($parent ?? []), (string) static::getTitle()];
    }

    /**
     * @return array<int, string>
     */
    private static function groupCrumb(mixed $group, string $label): array
    {
        return is_string($group) && $group !== '' && strcasecmp($group, $label) !== 0 ? [$group] : [];
    }
}
