<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum DerivationType: string implements HasColor, HasIcon, HasLabel
{
    case ComponentProcessing = 'COMPONENT_PROCESSING';
    case Aliquot = 'ALIQUOT';

    public function getLabel(): string
    {
        return match ($this) {
            self::ComponentProcessing => 'Component processing',
            self::Aliquot => 'Aliquot',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::ComponentProcessing => 'info',
            self::Aliquot => 'primary',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::ComponentProcessing => Heroicon::OutlinedClipboardDocumentList,
            self::Aliquot => Heroicon::OutlinedArchiveBox,
        };
    }
}
