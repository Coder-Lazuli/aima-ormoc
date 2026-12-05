<?php

namespace App\Filament\Concerns;

use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Services\BloodRequests\OpenRequestFinder;
use Filament\Facades\Filament;

/**
 * A page that lets staff pick one of the open blood requests (OpenRequestFinder), with the
 * `filament.forms.request-picker` view. The page says what the pick is narrowed by; the browser asks
 * `openRequests()` for more cards and for searches, which only reads, and only what this facility may see.
 */
trait PicksOpenRequests
{
    /**
     * What the requests must match: the blood type and Rh factor, and the component (any of them may be null).
     *
     * @return array{0: string|null, 1: string|null, 2: string|null}
     */
    abstract protected function requestNarrowing(): array;

    /**
     * The groups the page offers, "ours" and "network" unless it narrows them (Create batch offers only other facilities').
     *
     * @return list<string>
     */
    protected function requestGroups(): array
    {
        return OpenRequestFinder::GROUPS;
    }

    /**
     * One page of a group ("ours" or "network"), from the given offset.
     *
     * @return array{cards: list<array<string, mixed>>, total: int}
     */
    public function openRequests(string $group, int $offset = 0, string $search = ''): array
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        if ($staff === null || ! in_array($group, $this->requestGroups(), true)) {
            return ['cards' => [], 'total' => 0];
        }

        [$type, $rhFactor, $component] = $this->requestNarrowing();

        $page = app(OpenRequestFinder::class)->page($staff, $group, $type, $rhFactor, $component, $search, $offset);

        // Each card's id opens the request's page (in a new tab, from the card).
        $page['cards'] = array_map(fn (array $card): array => [...$card, 'url' => BloodRequestResource::getUrl('view', ['record' => $card['id']])], $page['cards']);
        $current = $this->currentRequestId();
        $blocked = $this->blockedRequests(array_map(fn (array $card): string => (string) $card['id'], $page['cards']));

        // The request the donation already has is shown, marked, and cannot be chosen again.
        if ($current !== null) {
            $page['cards'] = array_map(fn (array $card): array => [...$card, 'current' => (string) $card['id'] === $current], $page['cards']);
        }

        // A request that cannot take this pick is shown greyed out, with the reason.
        if ($blocked !== []) {
            $page['cards'] = array_map(fn (array $card): array => [...$card, 'blocked' => $blocked[(string) $card['id']] ?? null], $page['cards']);
        }

        return $page;
    }

    /**
     * Of these requests (by id), the ones that stay in the list but cannot be chosen, each with the reason (B92: disabled
     * with a reason).
     *
     * @param  list<string>  $requestIds
     * @return array<string, string> request id => reason
     */
    protected function blockedRequests(array $requestIds): array
    {
        return [];
    }

    /** The request the pick is replacing, which stays in the list but cannot be chosen. */
    protected function currentRequestId(): ?string
    {
        return null;
    }

    /**
     * What the view opens with: the first cards of each group. The signature changes with the narrowing, which
     * makes the browser start the picker again when the donor or the unit has changed.
     *
     * @return array{groups: array<string, array{cards: list<array<string, mixed>>, total: int}>, only: string|null, signature: string}
     */
    protected function requestPickerData(): array
    {
        return [
            'groups' => collect($this->requestGroups())->mapWithKeys(fn (string $group): array => [$group => $this->openRequests($group)])->all(),
            'only' => count($this->requestGroups()) === 1 ? $this->requestGroups()[0] : null,
            'signature' => implode('|', array_map(fn (?string $part): string => (string) $part, $this->requestNarrowing())),
        ];
    }
}
