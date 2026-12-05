<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum BloodUnitStatus: string implements HasColor, HasIcon, HasLabel
{
    case Processing = 'PROCESSING';
    case ProcessedToComponent = 'PROCESSED_TO_COMPONENT';
    case Quarantined = 'QUARANTINED';
    case Stored = 'STORED';
    case Issued = 'ISSUED';
    case IssuedUnreturned = 'ISSUED_UNRETURNED';
    case ToDiscard = 'TO_DISCARD';
    case Discarded = 'DISCARDED';
    case InTransit = 'IN_TRANSIT';
    case TransferredOutOfSystem = 'TRANSFERRED_OUT_OF_SYS';

    public function getLabel(): string
    {
        return match ($this) {
            self::Processing => 'Processing',
            self::ProcessedToComponent => 'Processed',
            self::Quarantined => 'Quarantined',
            self::Stored => 'Stored',
            self::Issued => 'Issued',
            self::IssuedUnreturned => 'Issued unreturned',
            self::ToDiscard => 'To discard',
            self::Discarded => 'Discarded',
            self::InTransit => 'In transit',
            self::TransferredOutOfSystem => 'Transferred out of system',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Processing => 'info',
            self::ProcessedToComponent => 'info',
            self::Quarantined => 'warning',
            self::Stored => 'success',
            self::Issued, self::IssuedUnreturned, self::InTransit, self::TransferredOutOfSystem => 'primary',
            self::ToDiscard, self::Discarded => 'danger',
        };
    }

    /**
     * R4.2 consolidated table: only PROCESSED_TO_COMPONENT and DISCARDED are
     * terminal.
     *
     * Deliberately excluded, per the same footnote:
     *  - ISSUED_UNRETURNED - "terminal in normal operation, but correctable
     *    indefinitely" via a backdated RETURNED_UNOPENED (R4.2.6), so it is
     *    never truly terminal.
     *  - TO_DISCARD - "not terminal despite appearances"; it resolves through
     *    DISCARDED (R4.2.8).
     *  - TRANSFERRED_OUT_OF_SYS - "not terminal despite appearances"; a unit
     *    may re-enter via any verified BSF (R4.2.7).
     */
    public function isTerminal(): bool
    {
        return $this === self::ProcessedToComponent || $this === self::Discarded;
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Processing => Heroicon::OutlinedArrowPath,
            self::ProcessedToComponent => Heroicon::OutlinedClipboardDocumentList,
            self::Quarantined => Heroicon::OutlinedExclamationTriangle,
            self::Stored => Heroicon::OutlinedArchiveBox,
            self::Issued => Heroicon::OutlinedCheckBadge,
            self::IssuedUnreturned, self::TransferredOutOfSystem => Heroicon::OutlinedArrowUturnRight,
            self::ToDiscard, self::Discarded => Heroicon::OutlinedNoSymbol,
            self::InTransit => Heroicon::OutlinedArrowUturnLeft,
        };
    }
}
