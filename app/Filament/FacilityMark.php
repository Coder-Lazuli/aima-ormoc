<?php

namespace App\Filament;

use App\Models\BloodServiceFacility;
use App\Models\BsfVerified;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * B99: a facility as its mark (its logo in a rounded square, its initials when it has none or the file will not load)
 * beside its name, for a Filament table cell, infolist entry, card or picker option.
 *
 * One helper for the three panels, fed from {@see BsfVerified::$logoUrl} and {@see BsfVerified::initials()}, so the
 * panels cannot disagree about a facility's mark. The name is escaped by the view.
 */
final class FacilityMark
{
    public const SMALL = 'sm';

    public const MEDIUM = 'md';

    public const LARGE = 'lg';

    /**
     * A facility's mark with its name. An unverified facility has no logo, so it is drawn as its initials.
     */
    public static function of(BsfVerified|BloodServiceFacility $facility, string $size = self::MEDIUM, bool $withName = true): HtmlString
    {
        if ($facility instanceof BloodServiceFacility) {
            $verified = $facility->verified;

            return $verified instanceof BsfVerified
                ? self::of($verified, $size, $withName)
                : self::draw((string) $facility->display_name, null, BsfVerified::initialsOf((string) $facility->display_name), $size, $withName);
        }

        return self::draw($facility->getFilamentName(), $facility->logoUrl, $facility->initials(), $size, $withName);
    }

    /** The mark from what a reader already holds (a logo URL and initials), when there is no model at hand. */
    public static function draw(string $name, ?string $logoUrl, ?string $initials, string $size = self::MEDIUM, bool $withName = true): HtmlString
    {
        return new HtmlString(view('components.facility-mark', [
            'name' => $name,
            'logoUrl' => $logoUrl,
            'initials' => $initials ?? '',
            'size' => $size,
            'withName' => $withName,
        ])->render());
    }

    /**
     * For a table column or infolist entry that names a facility: `->formatStateUsing(FacilityMark::cell('headedBy'))`.
     *
     * The cell keeps the text it already shows (its state, so a column's own wording and its sorting and searching
     * are untouched) and draws the facility's mark beside it. `$facility` is the relation to read from the record, or a
     * closure that returns the facility (a {@see BsfVerified}, a {@see BloodServiceFacility}, or null for none). With no
     * facility, or no text to show, the cell is left as it was.
     *
     * @param  string|Closure(Model): (BsfVerified|BloodServiceFacility|null)  $facility
     */
    public static function cell(string|Closure $facility, string $size = self::SMALL): Closure
    {
        return function (mixed $state, ?Model $record) use ($facility, $size): mixed {
            if ($record === null || blank($state)) {
                return $state;
            }

            $found = is_string($facility) ? data_get($record, $facility) : $facility($record);

            if (! $found instanceof BsfVerified && ! $found instanceof BloodServiceFacility) {
                return $state;
            }

            $verified = $found instanceof BloodServiceFacility ? $found->verified : $found;

            return self::draw(
                (string) $state,
                $verified?->logoUrl,
                $verified?->initials() ?? BsfVerified::initialsOf((string) $state),
                $size,
            );
        };
    }

    /**
     * A picker option: the facility's mark and name as the option's HTML. The select must allow HTML.
     */
    public static function option(BsfVerified|BloodServiceFacility $facility, ?string $suffix = null): string
    {
        $mark = self::of($facility, self::SMALL)->toHtml();

        return $suffix === null ? $mark : $mark.e($suffix);
    }
}
