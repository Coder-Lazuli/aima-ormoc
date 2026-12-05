<?php

use App\Enums\DonationAttemptStatus;
use App\Support\VisitStageGuidance;

it('names the step a donor is waiting for at every open stage, so a new stage cannot reach the donor with no words (R4.3)', function (): void {
    foreach (DonationAttemptStatus::cases() as $status) {
        if (! $status->isOpen()) {
            continue;
        }

        $guidance = VisitStageGuidance::for($status->value);

        expect($guidance['stage'])->not->toBe('', "{$status->value} names no step")
            ->and($guidance['instruction'])->not->toBe('');
    }
});

it('still tells the donor something when a visit is in a stage that names no step (R4.3)', function (): void {
    $guidance = VisitStageGuidance::for('SOMETHING_NEW');

    expect($guidance['stage'])->toBe('')
        ->and($guidance['instruction'])->not->toBe('');
});
