<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum ContactKind: string implements HasColor, HasIcon, HasLabel
{
    case Email = 'EMAIL';
    case PhoneNumber = 'PHONE_NUMBER';

    public function getLabel(): string
    {
        return match ($this) {
            self::Email => 'Email',
            self::PhoneNumber => 'Phone number',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Email => 'info',
            self::PhoneNumber => 'success',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Email => Heroicon::OutlinedEnvelope,
            self::PhoneNumber => Heroicon::OutlinedPhone,
        };
    }

    /**
     * Resolve a kind from a raw value (column value, form input, BackedEnum
     * value). Returns null for anything that is not a known kind so callers
     * can fail with a validation error instead of guessing wrong.
     */
    public static function fromValue(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }

        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

        return is_string($value) ? self::tryFrom(strtoupper(trim($value))) : null;
    }
}
