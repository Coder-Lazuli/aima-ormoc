<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * The sidebar icons of the People group (B166): a patient in a bed, a physician with a medical cross, and other personnel with a
 * name badge. The icon set the panels use (Heroicons) has a plain person and a group but nothing that tells these three apart, so each
 * is drawn to match its outline style, as BloodDropIcon's drop is: 24px grid, 1.5 stroke, round joins, currentColor so it follows the
 * sidebar's colours and dark mode. Filament wraps an Htmlable icon in its own sized span, so the svg fills that span.
 */
class PeopleIcons
{
    /** A patient: a head on a pillow, in a bed. */
    public static function patient(): HtmlString
    {
        return self::svg(
            '<path d="M3.5 5v14"/>'
            .'<path d="M3.5 15h17a1 1 0 0 1 1 1v3"/>'
            .'<circle cx="8" cy="10.5" r="2"/>'
            .'<path d="M12.5 12.5h5a3 3 0 0 1 3 3v-.5"/>',
        );
    }

    /** A physician: a person with a medical cross on the chest. */
    public static function physician(): HtmlString
    {
        return self::svg(
            '<circle cx="12" cy="6.5" r="3.25"/>'
            .'<path d="M5 20.5v-1a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v1"/>'
            .'<path d="M12 16.25v3.5M10.25 18h3.5"/>',
        );
    }

    /** Other personnel: a person wearing a name badge on a lanyard. */
    public static function personnel(): HtmlString
    {
        return self::svg(
            '<circle cx="12" cy="6.5" r="3.25"/>'
            .'<path d="M5 20.5v-1a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v1"/>'
            .'<path d="M12 14.5v1.5"/>'
            .'<rect x="9.75" y="16" width="4.5" height="4" rx=".75"/>',
        );
    }

    private static function svg(string $shapes): HtmlString
    {
        return new HtmlString(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
            .'stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" '
            .'style="width:100%;height:100%">'
            .$shapes
            .'</svg>'
        );
    }
}
