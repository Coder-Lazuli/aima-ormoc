<?php

use App\Actions\CancelBloodRequestAction;
use App\Actions\CancelRequestUnitAction;
use App\Actions\EditBloodRequestAction;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.1 - a request is cancelled when its last slot is, so cancelling the request cancels every slot that can still be
| cancelled: as the requesting facility's cancellation, with a linked unit returned to inventory, and leaving alone a
| slot that is already issued or handed over. Only an administrator of the requesting facility may.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->adminUser = T::user(T::profile('Head', 'Bank'));
    $this->admin = T::staff($this->adminUser, $this->bank, 'ADMINISTRATOR');
    $this->clerkUser = T::user(T::profile('Clerk', 'Blood'));
    $this->clerk = T::staff($this->clerkUser, $this->bank, 'STAFF');
});

it('cancels every slot still open as the requester\'s cancellation, frees a linked unit and cancels the request (R5.1)', function (): void {
    $request = T::request($this->bank, $this->admin, published: true);
    $pending = T::requestUnit($request, 'WHOLE_BLOOD');
    $linked = T::requestUnit($request, 'PACKED_RBC', RequestUnitStatus::OnSite->value);
    $unit = T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['component' => 'PACKED_RBC', 'request_id' => $request->getKey(), 'request_unit_id' => $linked->getKey()]);

    $cancelled = app(CancelBloodRequestAction::class)->handle($request, $this->admin);

    expect($cancelled)->toBe(2)
        ->and($pending->refresh()->status)->toBe(RequestUnitStatus::Cancelled)
        ->and($linked->refresh()->status)->toBe(RequestUnitStatus::Cancelled)
        ->and($pending->timeline()->latest('id')->first()->action)->toBe(RequestUnitAction::RequesterCancelled)
        ->and($request->refresh()->status)->toBe(BloodRequestStatus::Cancelled)
        // The unit goes back to ordinary stock.
        ->and($unit->fresh()->request_unit_id)->toBeNull()
        ->and($unit->fresh()->request_id)->toBeNull();
});

it('leaves a slot that is already issued as it is, and reads the request as cancelled, as cancelling its slots one by one does (R5.1)', function (): void {
    $request = T::request($this->bank, $this->admin);
    $issued = T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::Issued->value);
    $pending = T::requestUnit($request, 'PACKED_RBC');

    app(CancelBloodRequestAction::class)->handle($request, $this->admin);

    expect($issued->refresh()->status)->toBe(RequestUnitStatus::Issued)
        ->and($pending->refresh()->status)->toBe(RequestUnitStatus::Cancelled)
        ->and($request->refresh()->status)->toBe(BloodRequestStatus::Cancelled);
});

it('refuses plain staff, another facility\'s administrator, and a request with nothing left to cancel (R5.1)', function (string $case): void {
    $request = T::request($this->bank, $this->admin);
    T::requestUnit($request, 'WHOLE_BLOOD', $case === 'nothing left' ? RequestUnitStatus::Cancelled->value : RequestUnitStatus::Pending->value);

    $actor = match ($case) {
        'plain staff' => $this->clerk,
        'another facility' => T::staff(T::user(T::profile('Other', 'Admin')), T::facility('Other Blood Bank'), 'ADMINISTRATOR'),
        'nothing left' => $this->admin,
    };

    $attempt = fn () => app(CancelBloodRequestAction::class)->handle($request, $actor);

    $case === 'nothing left'
        ? expect($attempt)->toThrow(ValidationException::class)
        : expect($attempt)->toThrow(AuthorizationException::class);

    expect($request->units()->first()->status)->toBe($case === 'nothing left' ? RequestUnitStatus::Cancelled : RequestUnitStatus::Pending);
})->with(['plain staff', 'another facility', 'nothing left']);

it('offers Cancel request to the requesting facility\'s administrator while a slot can be cancelled, and cancels from the page (R5.1)', function (): void {
    $request = T::request($this->bank, $this->admin);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->clerkUser, 'facility');
    Filament::setTenant($this->bank);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])->assertActionHidden('cancelRequest');

    $this->actingAs($this->adminUser, 'facility');
    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionVisible('cancelRequest')
        ->callAction('cancelRequest')
        ->assertNotified('Request cancelled');

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::Cancelled);

    // Cancelled: nothing left, so the action is off, and says so (B92).
    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])->assertActionDisabledWithReason('cancelRequest');
});

it('leaves a paper request to its donation or unit: no cancelling, no emergency flag, no stock or donor search from its page (R5.2)', function (): void {
    $request = T::request($this->bank, $this->admin, forUnverifiedFacility: T::unverifiedFacility());
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');

    expect(fn () => app(CancelBloodRequestAction::class)->handle($request, $this->admin))->toThrow(AuthorizationException::class)
        ->and(fn () => app(CancelRequestUnitAction::class)->handle($slot, RequestUnitAction::RequesterCancelled, $this->admin))->toThrow(AuthorizationException::class)
        ->and(fn () => app(EditBloodRequestAction::class)->handle($request, $this->admin, ['is_emergency' => true]))->toThrow(AuthorizationException::class)
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Pending);

    $this->actingAs($this->adminUser, 'facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($this->bank);

    // The names can still be corrected (R2.7); nothing else is offered.
    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionHidden('cancelRequest')
        ->assertActionHidden('matchingUnits')
        ->assertActionHidden('matchingDonors')
        ->assertActionVisible('editRequest');
});
