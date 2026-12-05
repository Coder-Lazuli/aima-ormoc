<?php

use App\Models\BsfContact;
use App\Models\BsfVerified;
use Inertia\Testing\AssertableInertia as Assert;

it('exposes only verified contacts of the requested facility', function (): void {
    $facility = BsfVerified::factory()->bloodBank()->create();
    BsfContact::factory()->for($facility, 'facility')->create(['contact' => 'public-bank@example.org', 'kind' => 'EMAIL']);
    BsfContact::factory()->for($facility, 'facility')->create(['contact' => '+639171234567', 'kind' => 'PHONE_NUMBER']);
    BsfContact::factory()->for($facility, 'facility')->create(['contact' => 'UNVERIFIED_PRIVATE@example.org', 'verified_at' => null]);
    $removed = BsfContact::factory()->for($facility, 'facility')->create(['contact' => 'REMOVED_PRIVATE@example.org']);
    $removed->delete();
    BsfContact::factory()->create(['contact' => 'OTHER_FACILITY_PRIVATE@example.org']);

    $response = $this->get(route('facilities.show', $facility));

    // Membership, not order: which contacts are published is the contract.
    $response->assertInertia(fn (Assert $page) => $page
        ->component('facility-detail')
        ->has('facility.contacts', 2)
        ->where('facility.contacts', fn ($contacts): bool => collect($contacts)
            ->map(fn (array $c): string => $c['kind'].':'.$c['value'])
            ->sort()->values()->all() === ['EMAIL:public-bank@example.org', 'PHONE_NUMBER:+639171234567']));
    $response->assertDontSee('UNVERIFIED_PRIVATE')->assertDontSee('REMOVED_PRIVATE')->assertDontSee('OTHER_FACILITY_PRIVATE');

    $this->get(route('facilities.index'))->assertInertia(fn (Assert $page) => $page
        ->missing('facilities.0.contacts'));
});

it('returns no contacts when a facility has none or removes its last contact', function (): void {
    $facility = BsfVerified::factory()->bloodBank()->create();

    $this->get(route('facilities.show', $facility))->assertInertia(fn (Assert $page) => $page->has('facility.contacts', 0));

    $contact = BsfContact::factory()->for($facility, 'facility')->create();
    $this->get(route('facilities.show', $facility))->assertInertia(fn (Assert $page) => $page->has('facility.contacts', 1));
    $contact->delete();

    $this->get(route('facilities.show', $facility))->assertInertia(fn (Assert $page) => $page->has('facility.contacts', 0));
});

it('keeps contacts on inactive facilities unavailable', function (): void {
    $suspended = BsfVerified::factory()->suspended()->create();
    $decommissioned = BsfVerified::factory()->decommissioned()->create();
    BsfContact::factory()->for($suspended, 'facility')->create();
    BsfContact::factory()->for($decommissioned, 'facility')->create();

    $this->get(route('facilities.show', $suspended))->assertNotFound();
    $this->get(route('facilities.show', $decommissioned))->assertNotFound();
});
