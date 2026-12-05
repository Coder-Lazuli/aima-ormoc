<?php

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\Batches\Pages\CreateBatch;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use App\Services\BloodUnits\ReservableUnitFinder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.7, R5.2, R4.2.10 — the units Create batch and Add units list to choose from: the stock count's own rule (stored, unreserved, not
| expired, this facility's), narrowed by what they are reserved for. The list only reads, and never another facility's units.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->user = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->user, $this->bank, 'ADMINISTRATOR');
    $this->finder = app(ReservableUnitFinder::class);

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->user, 'facility');
    Filament::setTenant($this->bank);
});

function listed(array $page): array
{
    return array_column($page['cards'], 'serial');
}

function stockUnit(object $test, string $component = 'WHOLE_BLOOD', array $overrides = [], BloodUnitStatus $status = BloodUnitStatus::Stored): BloodUnit
{
    return T::unit($test->bank, $test->staff, $status, $overrides, $component);
}

it('lists stored, unreserved, unexpired units of this facility only, for another facility\'s stock (R4.2.7)', function (): void {
    $ok = stockUnit($this);
    stockUnit($this, status: BloodUnitStatus::Quarantined);
    stockUnit($this, overrides: ['expiration' => now()->subDay()]);
    stockUnit($this, overrides: ['destination_bsf_id' => T::facility('Receiving Blood Bank')->bsf_id]);
    $other = T::facility('Other Blood Bank');
    T::unit($other, T::staff(T::user(T::profile('Other', 'Clerk')), $other, 'ADMINISTRATOR'), BloodUnitStatus::Stored);

    $page = $this->finder->page($this->finder->stock($this->bank->getKey()));

    expect(listed($page))->toBe([$ok->getKey()])->and($page['total'])->toBe(1);
});

it('lists, for a request, exactly its blood type and Rh of the components it still has a slot for, blocking a unit that failed crossmatching against it (R4.2.5, R5.2)', function (): void {
    $request = T::request($this->bank, $this->staff, 'A', 'NEGATIVE', published: true);
    $fits = stockUnit($this, 'PACKED_RBC', ['type' => 'A', 'rh_factor' => 'NEGATIVE']);
    $failed = stockUnit($this, 'PACKED_RBC', ['type' => 'A', 'rh_factor' => 'NEGATIVE']);
    stockUnit($this, 'PLATELETS', ['type' => 'A', 'rh_factor' => 'NEGATIVE']);
    stockUnit($this, 'PACKED_RBC', ['type' => 'A', 'rh_factor' => 'POSITIVE']);
    stockUnit($this, 'PACKED_RBC', ['type' => 'B', 'rh_factor' => 'NEGATIVE']);
    BloodUnitTimeline::query()->create([
        'blood_id' => $failed->getKey(), 'request_id' => $request->getKey(), 'patient_id' => $request->patient_id, 'action' => BloodUnitAction::FailedCrossmatching,
        'bsf_verified_id_at_time' => $this->bank->getKey(), 'description' => 'Failed.', 'occured_at' => now(),
    ]);

    $page = $this->finder->page($this->finder->forRequest($this->bank->getKey(), 'A', 'NEGATIVE', ['PACKED_RBC']), requestId: $request->getKey());
    $cards = collect($page['cards'])->keyBy('serial');

    expect($page['total'])->toBe(2)
        ->and($cards[$fits->getKey()]['blocked'])->toBeNull()
        ->and($cards[$failed->getKey()]['blocked'])->toBe('Failed crossmatching with this patient');
});

it('lists, for a paper request, the blood type it names of any component (R5.2)', function (): void {
    $whole = stockUnit($this, 'WHOLE_BLOOD', ['type' => 'B', 'rh_factor' => 'POSITIVE']);
    $rbc = stockUnit($this, 'PACKED_RBC', ['type' => 'B', 'rh_factor' => 'POSITIVE']);
    stockUnit($this, 'PACKED_RBC', ['type' => 'B', 'rh_factor' => 'NEGATIVE']);

    $page = $this->finder->page($this->finder->forGroup($this->bank->getKey(), 'B+'));

    expect(listed($page))->toEqualCanonicalizing([$whole->getKey(), $rbc->getKey()])
        ->and($this->finder->page($this->finder->forGroup($this->bank->getKey(), 'nonsense'))['total'])->toBe(0);
});

it('shows ten units first and ten more each time, leaves out the added ones and finds a serial number (R4.2.7)', function (): void {
    $units = collect(range(1, 25))->map(fn (int $day): BloodUnit => stockUnit($this, overrides: ['expiration' => now()->addDays(10 + $day)]));

    $first = $this->finder->page($this->finder->stock($this->bank->getKey()));
    $second = $this->finder->page($this->finder->stock($this->bank->getKey()), offset: 10);
    $added = $this->finder->page($this->finder->stock($this->bank->getKey()), exclude: [$units[0]->getKey()]);
    $found = $this->finder->page($this->finder->stock($this->bank->getKey()), search: substr((string) $units[5]->getKey(), 0, 13));

    expect($first['total'])->toBe(25)
        ->and(listed($first))->toBe($units->take(10)->map->getKey()->all())
        ->and(listed($second))->toBe($units->slice(10, 10)->map->getKey()->values()->all())
        ->and($added['total'])->toBe(24)
        ->and(listed($added))->not->toContain($units[0]->getKey())
        ->and(listed($found))->toContain($units[5]->getKey());
});

it('is what Create batch opens its list with, by what the batch is for (R4.2.10)', function (): void {
    $stored = stockUnit($this, 'PACKED_RBC', ['type' => 'A', 'rh_factor' => 'NEGATIVE']);
    $other = stockUnit($this, 'PACKED_RBC', ['type' => 'B', 'rh_factor' => 'POSITIVE']);

    $page = Livewire::test(CreateBatch::class);

    // Each unit's serial number opens its page.
    expect($page->instance()->openUnits()['cards'][0]['url'])->toBe(BloodUnitResource::getUrl('view', ['record' => $page->instance()->openUnits()['cards'][0]['serial']]))
        ->and(listed($page->instance()->openUnits()))->toEqualCanonicalizing([$stored->getKey(), $other->getKey()])
        ->and(listed($page->instance()->openUnits(added: [$stored->getKey()])))->toBe([$other->getKey()]);

    $page->set('data.kind', 'paper')->set('data.paper_blood_group', 'A-');

    expect(listed($page->instance()->openUnits()))->toBe([$stored->getKey()]);
});
