<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum DonationAction: string implements HasColor, HasIcon, HasLabel
{
    case Applied = 'APPLIED';
    case ChangeToWalkIn = 'CHANGE_TO_WALK_IN';
    case ChangeToRequested = 'CHANGE_TO_REQUESTED';
    case RequestChanged = 'REQUEST_CHANGED';
    case PassedInterview = 'PASSED_INTERVIEW';
    case PassedPhysicalExamination = 'PASSED_PHYSICAL_EXAMINATION';
    case PassedCheckup = 'PASSED_CHECKUP';
    case PassedInitialScreening = 'PASSED_INITIAL_SCREENING';
    case Donated = 'DONATED';
    case Deferred = 'DEFERRED';
    case DeferralLifted = 'DEFERRAL_LIFTED';
    case DonorCancelled = 'DONOR_CANCELLED';
    case BloodBankCancelled = 'BLOOD_BANK_CANCELLED';
    /** B76: an administrator of the recording bank revealed the donation's screening markers. A domain-log entry, never an audit. */
    case ScreeningRevealed = 'SCREENING_REVEALED';
    /** R4.1: a recorded result's values were corrected while the attempt was open, or the result was found to have failed. A domain-log entry: it is not a step, so it never moves the attempt. */
    case StageCorrected = 'STAGE_CORRECTED';
    /** B29: the initial screening's result, recorded after the attempt ended without one. A domain-log entry: the attempt's end is untouched. */
    case ScreeningResultRecorded = 'SCREENING_RESULT_RECORDED';

    public function getLabel(): string
    {
        return match ($this) {
            self::Applied => 'Applied',
            self::ChangeToWalkIn => 'Changed to walk-in',
            self::ChangeToRequested => 'Changed to requested donation',
            self::RequestChanged => 'Request changed',
            self::PassedInterview => 'Passed interview',
            self::PassedPhysicalExamination => 'Passed physical examination',
            self::PassedCheckup => 'Passed checkup',
            self::PassedInitialScreening => 'Passed initial screening',
            self::Donated => 'Donated',
            self::Deferred => 'Deferred',
            self::DeferralLifted => 'Deferral lifted',
            self::DonorCancelled => 'Cancelled by donor',
            self::BloodBankCancelled => 'Cancelled by blood service facility',
            self::ScreeningRevealed => 'Screening result revealed',
            self::StageCorrected => 'Result corrected',
            self::ScreeningResultRecorded => 'Screening result recorded',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Applied, self::ChangeToWalkIn, self::ChangeToRequested, self::RequestChanged, self::DeferralLifted, self::StageCorrected, self::ScreeningResultRecorded => 'info',
            self::PassedInterview, self::PassedPhysicalExamination, self::PassedCheckup, self::PassedInitialScreening, self::Donated => 'success',
            self::Deferred => 'warning',
            self::DonorCancelled, self::BloodBankCancelled => 'danger',
            self::ScreeningRevealed => 'gray',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Applied => Heroicon::OutlinedClipboardDocument,
            self::ChangeToWalkIn, self::ChangeToRequested, self::RequestChanged => Heroicon::OutlinedArrowsRightLeft,
            self::PassedInterview => Heroicon::OutlinedChatBubbleLeftRight,
            self::PassedPhysicalExamination => Heroicon::OutlinedClipboardDocumentList,
            self::PassedCheckup => Heroicon::OutlinedBriefcase,
            self::PassedInitialScreening => Heroicon::OutlinedBeaker,
            self::Donated => Heroicon::OutlinedCheckBadge,
            self::Deferred, self::DeferralLifted => Heroicon::OutlinedPauseCircle,
            self::DonorCancelled, self::BloodBankCancelled => Heroicon::OutlinedNoSymbol,
            self::ScreeningRevealed => Heroicon::OutlinedEye,
            self::StageCorrected => Heroicon::OutlinedPencilSquare,
            self::ScreeningResultRecorded => Heroicon::OutlinedBeaker,
        };
    }

    /**
     * An entry that is only a note in the attempt's log: not a step, so it is not the "previous event" a step's time is
     * held to, and the donor never sees it.
     */
    public function isLogOnly(): bool
    {
        return in_array($this, [self::ScreeningRevealed, self::StageCorrected, self::ScreeningResultRecorded], true);
    }

    /** @return list<string> */
    public static function logOnlyValues(): array
    {
        return array_values(array_map(
            fn (self $action): string => $action->value,
            array_filter(self::cases(), fn (self $action): bool => $action->isLogOnly()),
        ));
    }

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Deferred, self::DonorCancelled, self::BloodBankCancelled, self::Donated => true,
            default => false,
        };
    }

    public function terminalStatus(): DonationAttemptStatus
    {
        return match ($this) {
            self::Deferred => DonationAttemptStatus::Deferred,
            self::DonorCancelled => DonationAttemptStatus::DonorCancelled,
            self::BloodBankCancelled => DonationAttemptStatus::BloodBankCancelled,
            self::Donated => DonationAttemptStatus::Donated,
            default => throw new \LogicException("Action {$this->value} does not terminalize an attempt."),
        };
    }

    public function requiresDetails(): bool
    {
        return in_array($this, [self::ChangeToWalkIn, self::ChangeToRequested, self::RequestChanged], true);
    }
}
