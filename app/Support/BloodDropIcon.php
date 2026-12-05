<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * A blood drop for the sidebar. The icon set the panels use (Heroicons) has
 * no droplet, so this is drawn to match its outline style: 24px grid, 1.5
 * stroke, round joins, currentColor so it follows the sidebar's colours and
 * dark mode. Filament wraps an Htmlable icon in its own sized span, so the svg
 * fills that span.
 */
class BloodDropIcon
{
    public static function outline(): HtmlString
    {
        return new HtmlString(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
            .'stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" '
            .'style="width:100%;height:100%">'
            .'<path d="M12 3C12 3 5.5 10 5.5 14.5a6.5 6.5 0 0 0 13 0C18.5 10 12 3 12 3Z"/>'
            .'</svg>'
        );
    }
}
