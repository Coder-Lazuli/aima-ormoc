<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum DonationAttemptStatus: string implements HasColor, HasIcon, HasLabel
{
    case WaitingInterview = 'WAITING_INTERVIEW';
    case WaitingExamination = 'WAITING_EXAMINATION';
    case WaitingCheckup = 'WAITING_CHECKUP';
    case WaitingInitialScreening = 'WAITING_INITIAL_SCREENING';
    case WaitingPhlebotomy = 'WAITING_PHLEBOTOMY';
    case Deferred = 'DEFERRED';
    case DonorCancelled = 'DONOR_CANCELLED';
    case BloodBankCancelled = 'BLOOD_BANK_CANCELLED';
    case Donated = 'DONATED';

    public function getLabel(): string
    {
        return match ($this) {
            self::WaitingInterview => 'Waiting interview',
            self::WaitingExamination => 'Waiting examination',
            self::WaitingCheckup => 'Waiting checkup',
            self::WaitingInitialScreening => 'Waiting initial screening',
            self::WaitingPhlebotomy => 'Waiting phlebotomy',
            self::Deferred => 'Deferred',
            self::DonorCancelled => 'Cancelled by donor',
            self::BloodBankCancelled => 'Cancelled by blood service facility',
            self::Donated => 'Donated',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::WaitingInterview, self::WaitingExamination, self::WaitingCheckup, self::WaitingInitialScreening, self::WaitingPhlebotomy => 'info',
            self::Deferred => 'warning',
            self::DonorCancelled, self::BloodBankCancelled => 'danger',
            self::Donated => 'success',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::WaitingInterview, self::WaitingCheckup, self::WaitingInitialScreening, self::WaitingPhlebotomy => Heroicon::OutlinedClock,
            self::WaitingExamination => Heroicon::OutlinedClipboardDocumentList,
            self::Deferred => Heroicon::OutlinedPauseCircle,
            self::DonorCancelled, self::BloodBankCancelled => Heroicon::OutlinedNoSymbol,
            self::Donated => Heroicon::OutlinedCheckCircle,
        };
    }

    /**
     * The values of every open status: the one place "an attempt in progress"
     * is defined, for the eligible list, the donor page and the start action.
     *
     * @return list<string>
     */
    public static function openValues(): array
    {
        return collect(self::cases())
            ->filter(fn (self $status): bool => $status->isOpen())
            ->map(fn (self $status): string => $status->value)
            ->values()
            ->all();
    }

    /**
     * The column on the attempt naming who did the step this status is waiting on, or null when
     * the attempt is not waiting. A step that passes and a step that ends in a deferral name
     * their person the same way.
     */
    public function personColumn(): ?string
    {
        return match ($this) {
            self::WaitingInterview => 'interviewed_by',
            self::WaitingExamination => 'examined_by',
            self::WaitingCheckup => 'checked_up_by',
            self::WaitingInitialScreening => 'screened_by',
            self::WaitingPhlebotomy => 'collected_by',
            default => null,
        };
    }

    /** The stage this status is waiting on, as kept on a deferral's entry; null when not waiting. */
    public function stageKey(): ?string
    {
        return match ($this) {
            self::WaitingInterview => 'interview',
            self::WaitingExamination => 'examination',
            self::WaitingCheckup => 'checkup',
            self::WaitingInitialScreening => 'screening',
            self::WaitingPhlebotomy => 'collection',
            default => null,
        };
    }

    public function isOpen(): bool
    {
        return match ($this) {
            self::WaitingInterview, self::WaitingExamination, self::WaitingCheckup, self::WaitingInitialScreening, self::WaitingPhlebotomy => true,
            self::Deferred, self::DonorCancelled, self::BloodBankCancelled, self::Donated => false,
        };
    }
}
