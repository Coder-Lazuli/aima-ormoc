<?php

use App\Enums\BloodUnitStatus;
use App\Enums\BsfStaffRole;
use App\Enums\DonationAttemptStatus;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ViewDonationAttempt;
use App\Models\DonationAttempt;
use App\Models\ScreeningReveal;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.4, B76: the pages say only that a donation's screening passed or failed. An administrator of the blood bank that
| recorded it can reveal the five markers for 15 minutes; plain staff, and any other bank, never see them.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Recording Bank');
    $this->admin = T::staff(T::user(T::profile('Admin', 'Ada')), $this->bank, BsfStaffRole::Administrator->value);
    $this->staff = T::staff(T::user(T::profile('Staff', 'Sam')), $this->bank, BsfStaffRole::Staff->value);

    // A donation that failed on HIV, so the marker is there to be found.
    $this->unit = T::screenedUnit($this->bank, $this->admin, BloodUnitStatus::ToDiscard, ['hiv_ag_ab' => true]);
    $this->attempt = DonationAttempt::factory()->create([
        'donor_id' => T::donor(T::profile('Donorsurname', 'Dolores'))->id,
        'blood_bank_id' => $this->bank->id,
        'status' => DonationAttemptStatus::Donated,
        'collected_blood_id' => $this->unit->serial_number,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('facility'));
});

function screeningPageAs($staff, string $page, $record)
{
    test()->actingAs($staff->user, 'facility');
    Filament::setTenant($staff->bsfVerified);

    return Livewire::test($page, ['record' => $record->getKey()]);
}

it('shows Failed with no marker to plain staff and to an administrator before a reveal, and offers the reveal to the administrator only (R4.2.4, B76)', function (string $page): void {
    $record = $page === ViewBloodUnit::class ? $this->unit : $this->attempt;

    screeningPageAs($this->staff, $page, $record)
        ->assertSee('Failed')
        ->assertDontSee('Reactive')
        ->assertDontSee('HBsAg')
        ->assertActionHidden('revealScreening');

    screeningPageAs($this->admin, $page, $record)
        ->assertSee('Failed')
        ->assertDontSee('Reactive')
        ->assertDontSee('HBsAg')
        ->assertActionVisible('revealScreening');
})->with([
    'unit page' => [ViewBloodUnit::class],
    'attempt page' => [ViewDonationAttempt::class],
]);

it('shows the markers to the administrator who revealed them, for 15 minutes only (R4.2.4, B76)', function (string $page): void {
    $record = $page === ViewBloodUnit::class ? $this->unit : $this->attempt;

    screeningPageAs($this->admin, $page, $record)
        ->callAction('revealScreening', ['reason' => 'Follow-up with the donor.'])
        ->assertHasNoActionErrors()
        ->assertSee('Reactive')
        ->assertSee('HBsAg')
        ->assertActionHidden('revealScreening');

    expect(ScreeningReveal::query()->count())->toBe(1);

    // Another administrator, or the same one after the window, sees no marker.
    $other = T::staff(T::user(T::profile('Admin', 'Other')), $this->bank, BsfStaffRole::Administrator->value);
    screeningPageAs($other, $page, $record)->assertDontSee('Reactive');

    $this->travel(ScreeningReveal::WINDOW_MINUTES + 1)->minutes();

    screeningPageAs($this->admin, $page, $record)->assertDontSee('Reactive');
})->with([
    'unit page' => [ViewBloodUnit::class],
    'attempt page' => [ViewDonationAttempt::class],
]);

it('refuses a reveal without a reason (R4.2.4, B76)', function (): void {
    screeningPageAs($this->admin, ViewBloodUnit::class, $this->unit)
        ->callAction('revealScreening', ['reason' => ''])
        ->assertHasActionErrors(['reason']);

    expect(ScreeningReveal::query()->count())->toBe(0);
});

it('does not reveal screening from a stale donation page', function (bool $alreadyOpen): void {
    $page = screeningPageAs($this->admin, ViewDonationAttempt::class, $this->attempt)
        ->assertActionVisible('revealScreening');
    if ($alreadyOpen) {
        $page->mountAction('revealScreening');
    }
    $this->attempt->increment('version');
    $events = $this->attempt->timeline()->count();

    if ($alreadyOpen) {
        $page->setActionData(['reason' => 'Discuss with the donor.'])->callMountedAction();
    } else {
        $page->mountAction('revealScreening')->assertActionNotMounted();
    }

    $page->assertSee('Check the updated data');
    expect(ScreeningReveal::query()->count())->toBe(0);
    expect($this->attempt->timeline()->count())->toBe($events);
})->with(['before opening' => false, 'before submitting' => true]);
