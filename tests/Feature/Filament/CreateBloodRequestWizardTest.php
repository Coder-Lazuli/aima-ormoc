<?php

use App\Actions\CreateBloodRequestAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\BloodRequests\Pages\CreateBloodRequest;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use App\Models\FormDraft;
use App\Services\Drafts\FormDrafts;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Wizard;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.1, R5.2, R5.6 (drafted, B186) — Record a blood request is three steps: the request (who, which patient, the blood, what is needed,
| with the patient's blood type checked when it is passed), the units from the facility's own stock for the slots (skippable), and a
| review with Create and, where it applies, Create & publish.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Requesting Blood Bank');
    $this->user = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->user, $this->bank, 'STAFF');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->user, 'facility');
    Filament::setTenant($this->bank);
});

/** The first step as the form holds it: for O+ whole blood unless said otherwise. */
function wizardForm(array $over = []): array
{
    return [
        'physician' => ppl('Dr. Lorna Reyes', physician: true),
        'patient' => ppat('Maria Dela Cruz'),
        'blood_type' => 'A|NEGATIVE',
        'lines' => 2,
        'component_1' => 'WHOLE_BLOOD',
        'quantity_1' => 1,
        'component_2' => 'PACKED_RBC',
        'quantity_2' => 2,
        ...$over,
    ];
}

function wizardUnit(object $test, string $component = 'WHOLE_BLOOD', array $overrides = [], BloodUnitStatus $status = BloodUnitStatus::Stored): BloodUnit
{
    return T::unit($test->bank, $test->staff, $status, ['type' => 'A', 'rh_factor' => 'NEGATIVE', ...$overrides], $component);
}

it('tells a patient with an open request of another blood type when the first step is passed (R5.6)', function (): void {
    $patient = ppat('Juan Cruz');
    app(CreateBloodRequestAction::class)->handle([
        'physician' => ppl('Dr. Lorna Reyes', physician: true), 'patient' => $patient, 'blood_type' => 'O', 'rh_factor' => 'POSITIVE',
        'slots' => [['component' => 'WHOLE_BLOOD', 'quantity' => 1]],
    ], $this->staff);

    Livewire::test(CreateBloodRequest::class)
        ->fillForm(wizardForm(['patient' => $patient]))
        ->goToWizardStep(2)
        ->assertHasFormErrors(['blood_type']);

    // A type the patient is already open for is allowed through.
    Livewire::test(CreateBloodRequest::class)
        ->fillForm(wizardForm(['patient' => $patient, 'blood_type' => 'O|POSITIVE']))
        ->goToWizardStep(2)
        ->assertHasNoFormErrors();
});

it('offers on the Units step only stored units of exactly the type and a component asked for, blocking one that failed crossmatching with the patient (R5.2, R4.2.5)', function (): void {
    $patient = (int) ppat('Maria Dela Cruz');
    $fits = wizardUnit($this);
    $failed = wizardUnit($this, 'PACKED_RBC');
    wizardUnit($this, 'PLATELETS');
    wizardUnit($this, 'WHOLE_BLOOD', ['rh_factor' => 'POSITIVE']);
    wizardUnit($this, 'WHOLE_BLOOD', status: BloodUnitStatus::Quarantined);

    BloodUnitTimeline::query()->create([
        'blood_id' => $failed->getKey(), 'request_id' => null, 'patient_id' => $patient, 'action' => BloodUnitAction::FailedCrossmatching,
        'bsf_verified_id_at_time' => $this->bank->getKey(), 'description' => 'Failed.', 'occured_at' => now(),
    ]);

    $page = Livewire::test(CreateBloodRequest::class)->fillForm(wizardForm(['patient' => (string) $patient]));
    $cards = collect($page->instance()->openUnits()['cards'])->keyBy('serial');

    expect($cards->keys()->all())->toEqualCanonicalizing([$fits->getKey(), $failed->getKey()])
        ->and($cards[$fits->getKey()]['blocked'])->toBeNull()
        ->and($cards[$failed->getKey()]['blocked'])->not->toBeNull();
});

it('checks each scan against what the first step asked for: the type, the component, the slots left and the patient (R5.2)', function (): void {
    $patient = (int) ppat('Maria Dela Cruz');
    $first = wizardUnit($this);
    $secondWhole = wizardUnit($this);
    $packed = wizardUnit($this, 'PACKED_RBC');
    $wrongType = wizardUnit($this, 'WHOLE_BLOOD', ['type' => 'B']);
    $platelets = wizardUnit($this, 'PLATELETS');
    $failed = wizardUnit($this, 'PACKED_RBC');
    BloodUnitTimeline::query()->create([
        'blood_id' => $failed->getKey(), 'request_id' => null, 'patient_id' => $patient, 'action' => BloodUnitAction::FailedCrossmatching,
        'bsf_verified_id_at_time' => $this->bank->getKey(), 'description' => 'Failed.', 'occured_at' => now(),
    ]);

    $page = Livewire::test(CreateBloodRequest::class)->fillForm(wizardForm(['patient' => (string) $patient]));
    $scan = fn (BloodUnit $unit, array $scanned = []): bool => $page->instance()->checkScan('serial', $unit->getKey(), null, null, $scanned)['ok'];

    expect($scan($first))->toBeTrue()
        ->and($scan($packed))->toBeTrue()
        ->and($scan($wrongType))->toBeFalse()
        ->and($scan($platelets))->toBeFalse()
        ->and($scan($failed))->toBeFalse()
        // One whole-blood slot: a second whole-blood unit has none.
        ->and($scan($secondWhole, [$first->getKey()]))->toBeFalse();
});

it('makes the request and links the chosen units on Create, and leaves it private (R5.1, R5.2)', function (): void {
    $unit = wizardUnit($this);

    Livewire::test(CreateBloodRequest::class)
        ->fillForm(wizardForm(['units' => [$unit->getKey()]]))
        ->call('submit')
        ->assertHasNoFormErrors();

    $request = BloodRequest::query()->sole();

    expect($request->published_at)->toBeNull()
        ->and($request->units()->count())->toBe(3)
        ->and($unit->fresh()->request_unit_id)->not->toBeNull()
        ->and($request->units()->where('status', 'PENDING')->count())->toBe(2);
});

it('makes the request even when no unit was chosen, which skips the Units step (R5.1)', function (): void {
    Livewire::test(CreateBloodRequest::class)
        ->fillForm(wizardForm())
        ->goToWizardStep(3)
        ->assertHasNoFormErrors()
        ->call('submit');

    expect(BloodRequest::query()->sole()->units()->where('status', 'PENDING')->count())->toBe(3);
});

it('publishes on Create & publish when no matching unit of the facility is left to link (R5.1)', function (): void {
    Livewire::test(CreateBloodRequest::class)
        ->fillForm(wizardForm())
        ->callAction('createAndPublish');

    expect(BloodRequest::query()->sole()->published_at)->not->toBeNull();
});

it('makes the request but does not publish it when a matching unit was left on the shelf, and says why (R5.1)', function (): void {
    wizardUnit($this);

    Livewire::test(CreateBloodRequest::class)
        ->fillForm(wizardForm())
        ->call('submit', true)
        ->assertNotified('The request was made but not published');

    expect(BloodRequest::query()->sole()->published_at)->toBeNull();
});

it('offers Create & publish on the review only while a slot is open and no matching unit is left to link (R5.1)', function (): void {
    $publish = "mountAction('createAndPublish')";

    // Nothing in stock: offered.
    Livewire::test(CreateBloodRequest::class)->fillForm(wizardForm())->assertSeeHtml($publish);

    // A unit in stock that was not chosen: not offered.
    $unit = wizardUnit($this);
    Livewire::test(CreateBloodRequest::class)->fillForm(wizardForm())->assertDontSeeHtml($publish);

    // The unit chosen for the one whole-blood slot, and the rest asked for is packed red cells with none in stock: offered again.
    Livewire::test(CreateBloodRequest::class)->fillForm(wizardForm(['units' => [$unit->getKey()]]))->assertSeeHtml($publish);

    // Every slot filled by the units chosen: nothing left to publish.
    $packed = [wizardUnit($this, 'PACKED_RBC'), wizardUnit($this, 'PACKED_RBC')];
    Livewire::test(CreateBloodRequest::class)
        ->fillForm(wizardForm(['units' => [$unit->getKey(), ...array_map(fn (BloodUnit $u): string => (string) $u->getKey(), $packed)]]))
        ->assertDontSeeHtml($publish);
});

it('keeps the entry when Next passes a step, never the review, and leaves out a unit that cannot be chosen now when it opens again (R8.4)', function (): void {
    $stays = wizardUnit($this);
    $goes = wizardUnit($this, 'PACKED_RBC');

    Livewire::test(CreateBloodRequest::class)
        ->fillForm(wizardForm(['is_emergency' => true, 'units' => [$stays->getKey(), $goes->getKey()]]))
        ->goToWizardStep(3);

    $kept = app(FormDrafts::class)->find($this->user, 'bsf:'.$this->bank->getKey(), 'create-blood-request')->data;

    expect($kept)->toMatchArray(['is_emergency' => true, 'blood_type' => 'A|NEGATIVE', 'units' => [$stays->getKey(), $goes->getKey()]])
        ->and($kept)->not->toHaveKeys(['publish', 'create', 'createAndPublish']);

    $goes->forceFill(['expiration' => now()->subDay()])->save();

    Livewire::test(CreateBloodRequest::class)
        ->assertSet('data.blood_type', 'A|NEGATIVE')
        ->assertSet('data.units', [$stays->getKey()])
        ->assertNotified('Your unfinished entry was restored');
});

it('deletes the draft once the request is made (R8.4)', function (): void {
    Livewire::test(CreateBloodRequest::class)->fillForm(wizardForm())->goToWizardStep(2);

    expect(FormDraft::query()->count())->toBe(1);

    Livewire::test(CreateBloodRequest::class)->fillForm(wizardForm())->call('submit');

    expect(FormDraft::query()->count())->toBe(0);
});

/** The labels of the steps the wizard has now, the ones that are shown. */
function wizardSteps($page): array
{
    $wizard = $page->instance()->form->getComponent(fn ($component): bool => $component instanceof Wizard);

    return collect($wizard->getChildSchema()->getComponents())->map(fn ($step): string => (string) $step->getLabel())->all();
}

it('has the Units step only while the facility holds a unit that could fill a slot, and keeps no unit chosen for a first step that has none (R5.1, B186)', function (): void {
    // Nothing in stock that fits: the step is not there, and Next goes from the request to the review.
    wizardUnit($this, 'PLATELETS');
    $none = Livewire::test(CreateBloodRequest::class)->fillForm(wizardForm());

    expect(wizardSteps($none))->toBe(['Request', 'Review']);

    // A unit of the type and a component asked for.
    $unit = wizardUnit($this);
    $some = Livewire::test(CreateBloodRequest::class)->fillForm(wizardForm());

    expect(wizardSteps($some))->toBe(['Request', 'Units', 'Review']);

    // The units chosen are dropped when the first step then asks for something nothing fits.
    $changed = Livewire::test(CreateBloodRequest::class)
        ->fillForm(wizardForm(['units' => [$unit->getKey()], 'blood_type' => 'AB|POSITIVE']))
        ->goToWizardStep(2)
        ->assertSet('data.units', []);

    expect(wizardSteps($changed))->toBe(['Request', 'Review']);
});
