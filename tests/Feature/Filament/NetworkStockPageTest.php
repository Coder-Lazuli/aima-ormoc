<?php

use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Filament\Facility\Pages\NetworkStock;
use App\Models\BsfContact;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R7.4 — the Network Stock page: a card per active verified facility with one total per
 * component, a blood type filter, and a slide-over with the full grid and the facility's
 * contacts. Counts only: never a unit.
 */

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'STAFF');

    $this->peer = T::facility('Peer Station');
    $this->peerStaff = T::staff(T::user(T::profile('Clerk', 'Peer')), $this->peer, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

/** @param  array<string, mixed>  $overrides */
function nsStored(object $test, $facility, $staff, int $times = 1, array $overrides = []): void
{
    foreach (range(1, $times) as $_) {
        T::unit($facility, $staff, BloodUnitStatus::Stored, $overrides);
    }
}

it('lists a card per active verified facility, the viewer\'s own first and marked (R7.4)', function (): void {
    $suspended = T::facility('Suspended Bank');
    $suspended->update(['status' => BsfStatus::Suspended->value]);
    $decommissioned = T::facility('Decommissioned Bank');
    $decommissioned->update(['status' => BsfStatus::Decommissioned->value]);

    $cards = Livewire::test(NetworkStock::class)->instance()->cards();

    expect($cards->pluck('name')->all())->toBe(['Ormoc Blood Bank', 'Peer Station'])
        ->and($cards->first()['own'])->toBeTrue()
        ->and($cards->last()['own'])->toBeFalse();

    Livewire::test(NetworkStock::class)
        ->assertSee('Your facility')
        ->assertDontSee('Suspended Bank')
        ->assertDontSee('Decommissioned Bank');
});

it('gives each card the counts per blood type and component, for the browser to total or filter (R7.4)', function (): void {
    nsStored($this, $this->peer, $this->peerStaff, 2, ['type' => 'O', 'rh_factor' => 'POSITIVE', 'component' => 'WHOLE_BLOOD']);
    nsStored($this, $this->peer, $this->peerStaff, 3, ['type' => 'A', 'rh_factor' => 'NEGATIVE', 'component' => 'WHOLE_BLOOD']);
    nsStored($this, $this->peer, $this->peerStaff, 1, ['type' => 'A', 'rh_factor' => 'NEGATIVE', 'component' => 'PLATELETS']);

    $page = Livewire::test(NetworkStock::class);
    $byType = $page->instance()->cards()->firstWhere('name', 'Peer Station')['byType'];

    expect($byType)->toHaveCount(8)
        ->and($byType['O|POSITIVE']['WHOLE_BLOOD'])->toBe(2)
        ->and($byType['A|NEGATIVE'])->toBe(['WHOLE_BLOOD' => 3, 'PACKED_RBC' => 0, 'PLATELETS' => 1, 'FRESH_FROZEN_PLASMA' => 0])
        ->and($byType['O|NEGATIVE'])->toBe(['WHOLE_BLOOD' => 0, 'PACKED_RBC' => 0, 'PLATELETS' => 0, 'FRESH_FROZEN_PLASMA' => 0])
        ->and(collect($byType)->sum(fn (array $row): int => $row['WHOLE_BLOOD']))->toBe(5);
});

it('counts only what is available: not reserved, expired or quarantined stock (R7.4, R5.4)', function (): void {
    nsStored($this, $this->peer, $this->peerStaff, 2);
    T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Quarantined);
    T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored, ['expiration' => now()->subDay()]);
    T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored, ['destination_bsf_id' => T::sourceFacility('Elsewhere')->getKey()]);

    $totals = Livewire::test(NetworkStock::class)->instance()->cards()->firstWhere('name', 'Peer Station')['byType'];

    expect(collect($totals)->flatten()->sum())->toBe(2);
});

it('initializes the client with the selected facility\'s counts and contacts and switches to a contactless facility (R7.4, R3.7)', function (): void {
    nsStored($this, $this->peer, $this->peerStaff, 4, ['type' => 'B', 'rh_factor' => 'POSITIVE', 'component' => 'PACKED_RBC']);
    BsfContact::factory()->for($this->peer, 'facility')->create(['contact' => 'peer@example.org']);
    BsfContact::factory()->for($this->peer, 'facility')->phoneNumber()->create(['contact' => '+639171234567']);

    $page = Livewire::test(NetworkStock::class)
        ->assertSeeHtml('aria-haspopup="dialog"')
        ->assertSeeHtml('aria-label="Available units by blood type and component"')
        ->assertSeeHtml('fi-in-table-repeatable')
        ->assertSeeHtml('aria-label="Email"')
        ->assertSeeHtml('aria-label="Phone number"')
        ->assertSeeHtml('x-text="contact.contact"')
        ->assertDontSee('View Location')
        ->assertDontSee('google.com/maps');

    expect(html_entity_decode($page->html(), ENT_QUOTES, 'UTF-8'))
        ->toContain("current?.byType['B|POSITIVE']['PACKED_RBC'] ?? 0")
        ->toContain("cellMarked('B|POSITIVE', 'PACKED_RBC')");

    foreach (array_keys($page->instance()->bloodTypeOptions()) as $type) {
        foreach (['WHOLE_BLOOD', 'PACKED_RBC', 'PLATELETS', 'FRESH_FROZEN_PLASMA'] as $component) {
            expect(html_entity_decode($page->html(), ENT_QUOTES, 'UTF-8'))
                ->toContain("current?.byType['{$type}']['{$component}'] ?? 0");
        }
    }

    $node = (new ExecutableFinder)->find('node');

    if ($node === null) {
        $this->markTestSkipped('node is not available on this machine.');
    }

    preg_match_all('/x-data="([^"]*)"/', $page->html(), $matches);
    $initialization = collect($matches[1])->map(fn (string $value): string => html_entity_decode($value, ENT_QUOTES, 'UTF-8'))
        ->first(fn (string $value): bool => str_contains($value, 'networkStock'));

    $process = new Process([$node, '-e', <<<'JS'
        const assert = require('node:assert/strict');
        const fs = require('node:fs');
        const vm = require('node:vm');
        const { initialization, peer, own } = JSON.parse(fs.readFileSync(0, 'utf8'));
        let factory;
        vm.runInNewContext(fs.readFileSync('public/js/app/network-stock.js', 'utf8'), {
            document: { addEventListener: (_, register) => register() },
            window: { Alpine: { data: (_, registered) => { factory = registered; } } },
        });
        const state = vm.runInNewContext(initialization, { networkStock: factory });
        state.$dispatch = () => {};
        state.open(peer);
        assert.equal(state.current.name, 'Peer Station');
        assert.equal(state.current.byType['B|POSITIVE'].PACKED_RBC, 4);
        assert.equal(Object.keys(state.current.byType).length, 8);
        for (const row of Object.values(state.current.byType)) assert.equal(Object.keys(row).length, 4);
        assert.deepEqual(Array.from(state.current.contacts, contact => contact.contact).sort(), ['+639171234567', 'peer@example.org']);
        state.type = 'B|POSITIVE';
        assert.equal(state.total(state.current.byType, 'PACKED_RBC'), 4);
        state.type = 'O|POSITIVE';
        assert.equal(state.total(state.current.byType, 'PACKED_RBC'), 0);
        state.type = '';
        assert.equal(state.total(state.current.byType, 'PACKED_RBC'), 4);
        state.open(own);
        assert.equal(state.current.name, 'Ormoc Blood Bank');
        assert.equal(state.current.contacts.length, 0);
        assert.equal(state.total(state.current.byType, 'PACKED_RBC'), 0);
        JS], base_path());
    $process->setInput(json_encode(['initialization' => $initialization, 'peer' => $this->peer->id, 'own' => $this->bank->id], JSON_THROW_ON_ERROR));
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
});

it('shows no unit-level data of another facility\'s stock (R7.4)', function (): void {
    T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored, ['serial_number' => 'PEER-SERIAL-0001', 'root_id' => 'PEER-SERIAL-0001']);

    expect(html_entity_decode(Livewire::test(NetworkStock::class)->html(), ENT_QUOTES, 'UTF-8'))
        ->not->toContain('PEER-SERIAL-0001');
});

it('takes the blood type to choose and the components to highlight from the address, and ignores anything else (R7.4)', function (): void {
    $page = Livewire::withQueryParams(['type' => 'O|POSITIVE', 'components' => ['PLATELETS', 'WHOLE_BLOOD', 'NOT_A_COMPONENT']])->test(NetworkStock::class)->instance();

    expect($page->selectedType())->toBe('O|POSITIVE')
        ->and($page->highlightedComponents())->toBe(['WHOLE_BLOOD', 'PLATELETS']);

    foreach ([['type' => 'Z|POSITIVE', 'components' => 'PLATELETS'], ['type' => ['O|POSITIVE'], 'components' => ['NOT_A_COMPONENT']], []] as $query) {
        $page = Livewire::withQueryParams($query)->test(NetworkStock::class)->instance();

        expect($page->selectedType())->toBe('')
            ->and($page->highlightedComponents())->toBe([]);
    }
});

it('is a Blood Units item, and closed to a suspended staff account (R7.4)', function (): void {
    expect(NetworkStock::getNavigationGroup())->toBe('Blood Units')
        ->and(NetworkStock::getNavigationLabel())->toBe('Network Stock')
        ->and(NetworkStock::canAccess())->toBeTrue();

    $this->staff->update(['suspended' => true]);
    $this->staffUser->unsetRelation('bsfStaffAccount');

    expect(NetworkStock::canAccess())->toBeFalse();
});

it('clears URL filters by navigating to the unfiltered network stock page', function (): void {
    $filtered = Livewire::withQueryParams([
        'type' => 'O|POSITIVE',
        'components' => ['PLATELETS', 'PACKED_RBC'],
    ])->test(NetworkStock::class);
    $document = new DOMDocument;
    @$document->loadHTML($filtered->html());
    $links = new DOMXPath($document);
    $clear = $links->query('//a[normalize-space(.)="Clear"]')->item(0);

    expect($clear)->not->toBeNull();
    expect($clear->getAttribute('href'))->toBe(NetworkStock::getUrl());
    expect($clear->hasAttribute('x-on:click'))->toBeFalse();
    expect($clear->hasAttribute('wire:navigate'))->toBeFalse();

    $page = Livewire::withQueryParams([])->test(NetworkStock::class)->instance();
    expect($page->selectedType())->toBe('')
        ->and($page->highlightedComponents())->toBe([]);
});
