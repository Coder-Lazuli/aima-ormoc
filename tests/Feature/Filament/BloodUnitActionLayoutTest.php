<?php

use App\Actions\RecordCrossmatchResultAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Models\BloodUnit;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentColor;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R4.2: the next lifecycle step stays prominent, actions honor policy denial, and a promoted
 * action is not duplicated in a menu. Per-action workflow and validation cases live beside this file.
 */

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

/**
 * The names registered at the top level of the page header, in order.
 *
 * assertOk() is required first: caching the header actions happens when the
 * page renders, so an unrendered component has nothing to list.
 *
 * @return list<string>
 */
function bloodUnitLayoutHeaderActions(BloodUnit $unit): array
{
    $page = Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertOk()
        ->instance();

    return array_values(array_filter(array_map(
        fn ($action): ?string => method_exists($action, 'getName') ? $action->getName() : null,
        $page->getCachedHeaderActions(),
    )));
}

it('makes the next lifecycle step prominent', function (): void {
    $staff = Filament::auth()->user()->bsfStaffAccount;

    expect(bloodUnitLayoutHeaderActions(T::unit($staff->bsfVerified, $staff, BloodUnitStatus::Processing)))
        ->toContain('processComponents')
        ->and(bloodUnitLayoutHeaderActions(T::unit($staff->bsfVerified, $staff, BloodUnitStatus::Quarantined)))
        ->toContain('recordScreening')
        ->and(bloodUnitLayoutHeaderActions(T::unit($staff->bsfVerified, $staff, BloodUnitStatus::ToDiscard)))
        ->toContain('confirmDiscard');
});

it('promotes the crossmatch for a unit linked to the facility\'s own request until one is on file (R4.2.5)', function (): void {
    $staff = Filament::auth()->user()->bsfStaffAccount;
    $request = T::request($staff->bsfVerified, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);

    $unit = T::unit($staff->bsfVerified, $staff, BloodUnitStatus::Stored, [
        'request_id' => $request->getKey(),
        'request_unit_id' => $slot->getKey(),
    ]);

    // Issuing is the request's (Issue units), so with a crossmatch on file nothing is promoted on the unit page.
    expect(bloodUnitLayoutHeaderActions($unit))->toContain('recordCrossmatch');

    app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $staff);

    expect(bloodUnitLayoutHeaderActions($unit->fresh()))->not->toContain('recordCrossmatch')->not->toContain('issue');
});

it('offers a screening result only while a unit of the donation still awaits it (R4.2.4)', function (): void {
    $staff = Filament::auth()->user()->bsfStaffAccount;

    // A unit held for discard after a failed result: the donation is screened, so there is no result left to take.
    $failed = T::unit($staff->bsfVerified, $staff, BloodUnitStatus::ToDiscard);

    Livewire::test(ViewBloodUnit::class, ['record' => $failed->getKey()])
        ->assertActionHidden('recordScreening');
});

it('keeps crossmatch and splitting reachable on free stock', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertActionEnabled('recordCrossmatch')
        ->assertActionEnabled('aliquot');
});

it('hides lifecycle changes after disposal is confirmed', function (): void {
    $staff = Filament::auth()->user()->bsfStaffAccount;

    $unit = T::unit($staff->bsfVerified, $staff, BloodUnitStatus::Discarded);
    $unit->timeline()->create([
        'action' => BloodUnitAction::Discarded,
        'recorded_by' => $staff->getKey(),
        'bsf_verified_id_at_time' => $staff->bsf_verified_id,
        'description' => 'Bag physically destroyed.',
        'occured_at' => now(),
    ]);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertActionHidden('processComponents')
        ->assertActionHidden('recordScreening')
        ->assertActionHidden('aliquot')
        ->assertActionHidden('confirmDiscard');
});

it('renders every colour this page uses as a real Filament palette entry', function (): void {
    // A colour is interpolated straight into a `fi-color-{name}` class and looked
    // up by exact key, so a stray capital letter is not a style nit — it renders
    // an element with no colour at all. Caught here because `Neutral` had been
    // typed on confirmDiscard and was invisible in review.
    $staff = Filament::auth()->user()->bsfStaffAccount;

    $unit = T::unit($staff->bsfVerified, $staff, BloodUnitStatus::Stored);

    $page = Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertOk()
        ->instance();

    $colors = collect($page->getCachedHeaderActions())
        ->flatMap(fn ($action): array => $action instanceof ActionGroup
            ? array_values($action->getFlatActions())
            : [$action])
        ->map(fn ($action): string|array|null => $action->getColor())
        ->filter(fn ($color): bool => is_string($color) && filled($color))
        ->unique();

    foreach ($colors as $color) {
        expect(FilamentColor::getColor($color))->not->toBeNull("Colour [{$color}] has no registered palette.");
    }
});

it('does not render duplicate controls for the promoted processing action', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Processing);

    $html = Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])->html();
    $document = new DOMDocument;
    $previous = libxml_use_internal_errors(true);

    try {
        $document->loadHTML($html);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }

    $controls = (new DOMXPath($document))->query('//button[normalize-space(.)="Record processing"] | //a[normalize-space(.)="Record processing"]');

    expect($controls->length)->toBe(1);
});
