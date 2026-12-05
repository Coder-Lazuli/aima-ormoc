<?php

namespace App\Support;

use Filament\Support\Contracts\HasLabel;

/**
 * R7.5 — the sources that make up the unified domain log.
 *
 * v13 specifies four and all four are unioned: `blood_unit_timeline`,
 * `donation_attempt_timeline`, `request_unit_timeline`, and
 * `blood_drive_timeline`; R4.2.10 adds a fifth, `blood_batch_timeline`. The drive source needs none of R5.3's write side to
 * be readable — it is a projection over the timeline table alone — so the union
 * and the source filter are both driven straight off `cases()`.
 */
enum DomainLogSource: string implements HasLabel
{
    case BloodUnit = 'blood_unit_timeline';
    case DonationAttempt = 'donation_attempt_timeline';
    case RequestUnit = 'request_unit_timeline';
    case BloodDrive = 'blood_drive_timeline';
    /** R4.2.10: the events of a batch of units going to another facility (the units' own entries are the blood unit source). */
    case BloodBatch = 'blood_batch_timeline';

    public function getLabel(): string
    {
        return match ($this) {
            self::BloodUnit => 'Blood unit',
            self::DonationAttempt => 'Donation attempt',
            self::RequestUnit => 'Blood request',
            self::BloodDrive => 'Blood drive',
            self::BloodBatch => 'Blood batch',
        };
    }

    /**
     * The prefix that makes a row's id unique across the union. A bare id is
     * not, because each source counts from 1 independently, and Filament needs
     * a single stable key per row for selection and pagination.
     */
    public function uidPrefix(): string
    {
        return match ($this) {
            self::BloodUnit => 'bu-',
            self::DonationAttempt => 'da-',
            self::RequestUnit => 'ru-',
            self::BloodDrive => 'bd-',
            self::BloodBatch => 'bb-',
        };
    }
}
