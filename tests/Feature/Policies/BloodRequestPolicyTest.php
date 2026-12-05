<?php

use App\Policies\BloodRequestPolicy;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.1 - who may publish a request, edit it or cancel it. The policy answers only who may (role,
| the requesting facility, never a paper request); whether the request's state allows it is the button's reason
| (RequestActionReasons) and each action's own refusal (B92).
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->other = T::facility('Other Blood Bank');
    $this->admin = T::staff(T::user(T::profile('Head', 'Bank')), $this->bank, 'ADMINISTRATOR');
    $this->clerk = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'STAFF');
});

it('keeps publishing and editing gated the way R5.1 stated', function (): void {
    $request = T::request($this->bank, $this->admin);
    $policy = app(BloodRequestPolicy::class);

    // Unchanged by this phase, asserted so a refactor cannot quietly widen them.
    expect($policy->publish($this->admin->user, $request))->toBeTrue()
        ->and($policy->edit($this->clerk->user, $request))->toBeTrue();

    $stranger = T::staff(T::user(T::profile()), $this->other, 'ADMINISTRATOR');

    expect($policy->publish($stranger->user, $request))->toBeFalse()
        ->and($policy->edit($stranger->user, $request))->toBeFalse();
});

it('lets only an administrator of the requesting facility cancel (R5.1)', function (): void {
    $request = T::request($this->bank, $this->admin);
    $policy = app(BloodRequestPolicy::class);
    $stranger = T::staff(T::user(T::profile()), $this->other, 'ADMINISTRATOR');

    expect($policy->cancel($this->admin->user, $request))->toBeTrue()
        ->and($policy->cancel($this->clerk->user, $request))->toBeFalse()
        ->and($policy->cancel($stranger->user, $request))->toBeFalse();
});

it('offers neither publishing nor cancelling on a paper request, only the editing of its names (R5.2, R2.7)', function (): void {
    $request = T::request($this->bank, $this->admin, forUnverifiedFacility: T::unverifiedFacility());
    $policy = app(BloodRequestPolicy::class);

    expect($policy->publish($this->admin->user, $request))->toBeFalse()
        ->and($policy->edit($this->admin->user, $request))->toBeTrue()
        ->and($policy->cancel($this->admin->user, $request))->toBeFalse();
});
