<?php

use App\Enums\BsfKind;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;

function staffAtVerified(BsfKind $kind): BsfStaffAccount
{
    $facility = new BsfVerified(['kind' => $kind]);

    return (new BsfStaffAccount)->setRelation('bsfVerified', $facility);
}

it('allows bank-only actions for staff at a blood bank', function (): void {
    expect(staffAtVerified(BsfKind::BloodBank)->canPerformBankOnlyActions())->toBeTrue();
});

it('denies bank-only actions for staff at a blood station', function (): void {
    expect(staffAtVerified(BsfKind::BloodStation)->canPerformBankOnlyActions())->toBeFalse();
});

it('denies bank-only actions when there is no verified facility', function (): void {
    $staff = (new BsfStaffAccount)->setRelation('bsfVerified', null);

    expect($staff->canPerformBankOnlyActions())->toBeFalse();
});

it('is kind-driven, not role-driven', function (): void {
    $adminAtBank = new BsfStaffAccount(['role' => 'ADMINISTRATOR'])
        ->setRelation('bsfVerified', new BsfVerified(['kind' => BsfKind::BloodBank]));

    expect($adminAtBank->canPerformBankOnlyActions())->toBeTrue();
});
