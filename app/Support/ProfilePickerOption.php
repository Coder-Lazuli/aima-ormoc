<?php

namespace App\Support;

use App\Enums\ProfileBlockStatus;
use App\Models\Profile;
use Illuminate\Support\Carbon;

/**
 * One person as a row in a "pick a person" select: the picture, the full name
 * and, beneath it, sex and birthdate. Shared by the create-user wizard and the
 * donation attempt wizard, so a person looks the same in both.
 *
 * Rows are taller on purpose so the picture is clear; the chosen value in the
 * closed field is a compact single line. A blocked person (R2.2) is marked, so
 * staff see it before picking them. A note (why the person cannot be picked)
 * dims the row. Every value is escaped, because the select renders this as HTML.
 */
final class ProfilePickerOption
{
    public static function html(Profile $profile, bool $compact = false, ?string $note = null): string
    {
        $sex = $profile->sex instanceof \BackedEnum ? $profile->sex->value : (string) $profile->sex;
        $birthdate = $profile->birthdate !== null ? Carbon::parse($profile->birthdate)->format('M j, Y') : 'no birthdate';
        $name = e($profile->full_name);
        $details = e(ucfirst(strtolower($sex)).' · '.$birthdate);
        $size = $compact ? 28 : 44;
        $avatar = e($profile->avatar_url);

        $blocked = $profile->block_status === ProfileBlockStatus::Blocked;
        $badge = $blocked
            ? ' <span style="font-size: 0.6875rem; font-weight: 600; color: rgb(185 28 28); border: 1px solid currentColor; border-radius: 9999px; padding: 0 0.375rem; margin-left: 0.25rem;">Blocked</span>'
            : '';

        $noteHtml = $note !== null
            ? ' <span style="font-size: 0.6875rem; font-weight: 600; opacity: 0.8; border: 1px solid currentColor; border-radius: 9999px; padding: 0 0.375rem; margin-left: 0.25rem;">'.e($note).'</span>'
            : '';

        $text = $compact
            ? "<span>{$name} · {$details}{$badge}{$noteHtml}</span>"
            : "<span style=\"display: flex; flex-direction: column; line-height: 1.25;\"><span style=\"font-weight: 500;\">{$name}{$badge}{$noteHtml}</span><span style=\"font-size: 0.75rem; opacity: 0.7;\">{$details}</span></span>";

        $plainName = e($profile->full_name);

        return '<span data-person-name="'.$plainName.'" data-person-avatar="'.$avatar.'" style="display: flex; align-items: center; gap: 0.75rem; padding: '.($compact ? '0' : '0.375rem 0').";\"><img src=\"{$avatar}\" alt=\"\" width=\"{$size}\" height=\"{$size}\" style=\"border-radius: 9999px; flex: none; object-fit: cover;\">{$text}</span>";
    }
}
