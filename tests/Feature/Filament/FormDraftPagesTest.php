<?php

use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\Batches\Pages\CreateBatch;
use App\Filament\Facility\Resources\DonationAttempts\Pages\RecordDonationAttempt;
use App\Models\BloodBatch;
use App\Models\FormDraft;
use App\Services\Drafts\FormDrafts;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R8.4 (drafted, B183) — Create batch and Record donation attempt keep what was entered each time Next passes a step, fill it in
| when the form is opened again (the steps check it again on Next), and delete it once the form is submitted or discarded.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'STAFF');
    $this->peer = T::facility('Receiving Blood Bank');
    T::staff(T::user(T::profile('Receiver', 'Blood')), $this->peer, 'STAFF');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

function draftOf(object $test, string $form): ?array
{
    return app(FormDrafts::class)->find($test->staffUser, 'bsf:'.$test->bank->getKey(), $form)?->data;
}

it('keeps the batch entered so far on Next, and fills the form with it when it is opened again (R8.4)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    Livewire::test(CreateBatch::class)
        ->fillForm(['destination_bsf_id' => $this->peer->bsf_id, 'units' => [$unit->getKey()]])
        ->goToWizardStep(4);

    expect(draftOf($this, 'create-batch'))->toMatchArray(['kind' => 'facility', 'destination_bsf_id' => $this->peer->bsf_id, 'units' => [$unit->getKey()]]);

    Livewire::test(CreateBatch::class)
        ->assertSet('data.destination_bsf_id', $this->peer->bsf_id)
        ->assertSet('data.units', [$unit->getKey()])
        ->assertNotified('Your unfinished entry was restored');
});

it('leaves out of a restored batch the units that can no longer be added, and says so (R8.4, R4.2.10)', function (): void {
    $stays = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $goes = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    Livewire::test(CreateBatch::class)
        ->fillForm(['destination_bsf_id' => $this->peer->bsf_id, 'units' => [$stays->getKey(), $goes->getKey()]])
        ->goToWizardStep(4);

    $goes->forceFill(['expiration' => now()->subDay()])->save();

    Livewire::test(CreateBatch::class)
        ->assertSet('data.units', [$stays->getKey()])
        ->assertNotified('Your unfinished entry was restored');
});

it('never keeps the typed physician and patient of a paper request (R8.4)', function (): void {
    Livewire::test(CreateBatch::class)
        ->fillForm(['kind' => 'paper', 'paper_facility_id' => $this->peer->bsf_id, 'physician' => 'DR JUAN DELA CRUZ', 'patient_name' => 'MARIA SANTOS CRUZ', 'paper_blood_group' => 'A|POSITIVE'])
        ->goToWizardStep(2);

    $kept = draftOf($this, 'create-batch');

    expect($kept)->toMatchArray(['kind' => 'paper', 'paper_blood_group' => 'A|POSITIVE'])
        ->and($kept)->not->toHaveKeys(['physician', 'patient_name']);
});

it('deletes the draft once the batch is made (R8.4)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    Livewire::test(CreateBatch::class)
        ->fillForm(['destination_bsf_id' => $this->peer->bsf_id, 'units' => [$unit->getKey()]])
        ->goToWizardStep(4)
        ->call('submit');

    expect(BloodBatch::query()->count())->toBe(1)
        ->and(FormDraft::query()->count())->toBe(0);
});

it('discards the draft on request, and offers that only while there is one (R8.4)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    Livewire::test(CreateBatch::class)
        ->assertActionHidden('discardDraft')
        ->fillForm(['destination_bsf_id' => $this->peer->bsf_id, 'units' => [$unit->getKey()]])
        ->goToWizardStep(4)
        ->assertActionVisible('discardDraft')
        ->callAction('discardDraft')
        ->assertRedirect(CreateBatch::getUrl());

    expect(FormDraft::query()->count())->toBe(0);
});

it('does not show one person\'s draft to another (R8.4)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    Livewire::test(CreateBatch::class)
        ->fillForm(['destination_bsf_id' => $this->peer->bsf_id, 'units' => [$unit->getKey()]])
        ->goToWizardStep(4);

    $colleague = T::user(T::profile('Second', 'Clerk'));
    T::staff($colleague, $this->bank, 'STAFF');
    $this->actingAs($colleague, 'facility');

    Livewire::test(CreateBatch::class)->assertSet('data.units', [])->assertNotNotified();
});

it('keeps a donation attempt\'s source and the person picked, never what is typed about a new person (R8.4)', function (): void {
    $donor = T::donor(T::profile('Existing', 'Ela'));

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['source' => 'facility', 'profile_id' => $donor->profile_id, 'target' => 'inventory', 'last_name' => 'Typed', 'first_name' => 'Tina', 'email' => 'tina@example.com', 'phone' => '09171234567'])
        ->goToNextWizardStep();

    $kept = draftOf($this, 'record-donation-attempt');

    expect($kept)->toMatchArray(['source' => 'facility', 'profile_id' => $donor->profile_id, 'target' => 'inventory'])
        ->and($kept)->not->toHaveKeys(['last_name', 'first_name', 'email', 'phone', 'photo', 'started_at', 'parental_consent']);

    Livewire::test(RecordDonationAttempt::class)
        ->assertSet('data.profile_id', $donor->profile_id)
        ->assertSet('data.last_name', null);
});

it('starts a donation attempt opened for a donor from that donor, not from the draft (R8.4)', function (): void {
    $draftedFor = T::donor(T::profile('Drafted', 'Dina'));
    $openedFor = T::donor(T::profile('Opened', 'Odette'));

    Livewire::test(RecordDonationAttempt::class)
        ->fillForm(['source' => 'facility', 'profile_id' => $draftedFor->profile_id, 'target' => 'inventory'])
        ->goToNextWizardStep();

    Livewire::withQueryParams(['donor' => $openedFor->getKey()])->test(RecordDonationAttempt::class)
        ->assertSet('data.profile_id', $openedFor->profile_id)
        ->assertNotNotified();
});
