<?php

use App\Actions\ReceiveTransferredUnitAction;
use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\DerivationType;
use App\Filament\Facility\Resources\IncomingUnits\Pages\ViewIncomingUnit;
use App\Filament\Facility\Resources\TransferredUnits\Pages\ViewTransferredUnit;
use App\Models\BloodUnit;
use App\Models\BloodUnitCustodySnapshot;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.7, R7.4 — the incoming and the transferred pages are laid out as a unit's own page is, and each shows only what its
| facility may know of a unit it does not hold.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->sender = T::facility('Sending Blood Bank');
    $this->senderStaff = T::staff(T::user(T::profile('Sender', 'Staff')), $this->sender, 'ADMINISTRATOR');
    $this->receiver = T::facility('Receiving Blood Bank');
    $this->receiverStaff = T::staff(T::user(T::profile('Receiver', 'Admin')), $this->receiver, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
});

/** The infolist's entries by name. */
function restrictedPage(string $page, string $key): array
{
    $components = collect(Livewire::test($page, ['record' => $key])->instance()->getSchema('infolist')->getFlatComponents());

    return [$components->filter(fn ($component): bool => $component instanceof TextEntry)->keyBy->getName()->all()];
}

/** A unit of the sender's that carries the outside identifiers, set aside for the receiver. */
function senderUnit(array $overrides = []): BloodUnit
{
    $unit = T::unit(test()->sender, test()->senderStaff, BloodUnitStatus::Stored, [
        'type' => 'A',
        'rh_factor' => 'NEGATIVE',
        'expiration' => '2026-12-08 12:10:00',
        'current_approx_volume_ml' => 300,
        'min_temp_c' => 2,
        'max_temp_c' => 6,
        'external_din' => 'DIN-RESTRICTED-1',
        'external_product_code' => 'E0000',
        'external_serial_number' => 'OUTSIDE-RESTRICTED-1',
        ...$overrides,
    ], component: 'PACKED_RBC');

    return T::setAside($unit, test()->receiver, test()->senderStaff);
}

it('shows the incoming page the storage range and outside identifiers, and leaves out the parent unit and who screened it (R4.2.7, R7.4)', function (): void {
    $this->actingAs($this->receiverStaff->user, 'facility');
    Filament::setTenant($this->receiver);

    $parent = T::unit($this->sender, $this->senderStaff, BloodUnitStatus::Stored);
    $unit = senderUnit(['parent_id' => $parent->serial_number, 'final_screened_by' => 'Nurse Quintanilla', 'final_screened_at' => now()->subDay()]);

    $page = Livewire::test(ViewIncomingUnit::class, ['record' => $unit->getKey()]);
    [$entries] = restrictedPage(ViewIncomingUnit::class, $unit->getKey());

    expect($entries['storage_temperature']->getState())->toBe('2 to 6 °C')
        ->and($entries['external_din']->getState())->toBe('DIN-RESTRICTED-1')
        ->and($entries['external_product_code']->getState())->toBe('E0000')
        ->and($entries['external_serial_number']->getState())->toBe('OUTSIDE-RESTRICTED-1')
        // Filament leaves a hidden entry out of the page's components, so each of these is absent, not just invisible.
        ->and($entries)->not->toHaveKeys(['parent_id', 'donor_name', 'request', 'donation_attempt', 'final_screened_by']);

    $page->assertDontSee($parent->serial_number)
        ->assertDontSee('Nurse Quintanilla')
        ->assertDontSee('Derived from');
});

it('marks an aliquot on the incoming page without saying which unit it was split from, and no other unit (R4.2.3, R4.2.7, R7.4)', function (?DerivationType $derivation, bool $marked): void {
    $this->actingAs($this->receiverStaff->user, 'facility');
    Filament::setTenant($this->receiver);

    $parent = T::unit($this->sender, $this->senderStaff, BloodUnitStatus::Stored);
    $unit = senderUnit($derivation === null ? [] : ['derivation_type' => $derivation, 'parent_id' => $parent->serial_number]);

    [$entries] = restrictedPage(ViewIncomingUnit::class, $unit->getKey());

    expect(isset($entries['aliquot']))->toBe($marked);

    Livewire::test(ViewIncomingUnit::class, ['record' => $unit->getKey()])->assertDontSee($parent->serial_number);
})->with([
    'an aliquot' => [DerivationType::Aliquot, true],
    'a processed component' => [DerivationType::ComponentProcessing, false],
    'a unit that was not derived' => [null, false],
]);

it('marks an aliquot on the transferred page as it was when it left (R4.2.3, R7.4)', function (): void {
    $parent = T::unit($this->sender, $this->senderStaff, BloodUnitStatus::Stored);
    $unit = senderUnit(['derivation_type' => DerivationType::Aliquot, 'parent_id' => $parent->serial_number]);

    app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $this->senderStaff);

    $snapshot = BloodUnitCustodySnapshot::query()->where('blood_id', $unit->serial_number)->sole();

    $this->actingAs($this->senderStaff->user, 'facility');
    Filament::setTenant($this->sender);

    [$entries] = restrictedPage(ViewTransferredUnit::class, $snapshot->getKey());

    expect($snapshot->derivation_type)->toBe(DerivationType::Aliquot)
        ->and(isset($entries['aliquot']))->toBeTrue();

    // A unit that was not an aliquot is not marked.
    $plain = senderUnit(['external_din' => 'DIN-PLAIN-1', 'external_serial_number' => 'OUTSIDE-PLAIN-1']);
    app(TransferBloodUnitAction::class)->dispatch($plain->fresh(), $this->senderStaff);
    $plainSnapshot = BloodUnitCustodySnapshot::query()->where('blood_id', $plain->serial_number)->sole();

    [$plainEntries] = restrictedPage(ViewTransferredUnit::class, $plainSnapshot->getKey());

    expect(isset($plainEntries['aliquot']))->toBeFalse();
});

it('keeps the transferred page to what the facility held: the storage range and the outside identifiers as they were (R7.4)', function (): void {
    $unit = senderUnit(['parent_id' => ($parent = T::unit($this->sender, $this->senderStaff, BloodUnitStatus::Stored))->serial_number, 'final_screened_by' => 'Nurse Quintanilla', 'final_screened_at' => now()->subDay()]);

    app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $this->senderStaff);
    app(ReceiveTransferredUnitAction::class)->handle($unit->fresh(), $this->receiver, $this->receiverStaff);

    $snapshot = BloodUnitCustodySnapshot::query()->where('blood_id', $unit->serial_number)->sole();

    // The unit's own row changes after it leaves; the page keeps to what the facility held.
    BloodUnit::query()->whereKey($unit->getKey())->update(['external_din' => 'DIN-CHANGED', 'min_temp_c' => 9, 'current_approx_volume_ml' => 10]);

    $this->actingAs($this->senderStaff->user, 'facility');
    Filament::setTenant($this->sender);

    $page = Livewire::test(ViewTransferredUnit::class, ['record' => $snapshot->getKey()]);
    [$entries] = restrictedPage(ViewTransferredUnit::class, $snapshot->getKey());

    expect($entries['storage_temperature']->getState())->toBe('2 to 6 °C')
        ->and($entries['external_din']->getState())->toBe('DIN-RESTRICTED-1')
        ->and($entries['external_product_code']->getState())->toBe('E0000')
        ->and($entries['external_serial_number']->getState())->toBe('OUTSIDE-RESTRICTED-1')
        ->and($entries['parent_id']->getState())->toBe($parent->serial_number)
        ->and($entries['final_screened_by']->getState())->toBe('Nurse Quintanilla');

    $page->assertDontSee('DIN-CHANGED');
});

it('says a snapshot taken before the new fields were kept has them as not recorded (R7.4)', function (): void {
    $unit = senderUnit();
    app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $this->senderStaff);

    $snapshot = BloodUnitCustodySnapshot::query()->where('blood_id', $unit->serial_number)->sole();
    $snapshot->forceFill(['min_temp_c' => null, 'max_temp_c' => null, 'external_din' => null, 'external_product_code' => null, 'external_serial_number' => null])->save();

    $this->actingAs($this->senderStaff->user, 'facility');
    Filament::setTenant($this->sender);

    [$entries] = restrictedPage(ViewTransferredUnit::class, $snapshot->getKey());

    expect($entries['storage_temperature']->getState())->toBeNull()
        ->and($entries['external_din']->getState())->toBeNull()
        ->and($entries)->not->toHaveKey('external_serial_number');
});
