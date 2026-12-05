<?php

namespace App\Services;

use App\Enums\BloodComponent;
use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Enums\ContactKind;
use App\Models\BsfContact;
use App\Models\BsfScarcityThreshold;
use App\Models\BsfVerified;
use App\Support\BarangayReference;
use App\Support\Geo;
use App\Support\GeoSql;
use Closure;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * R5.4's public tier: the facility directory and a facility's live scarcity.
 *
 * It also answers the donor panel's request page, which lists the blood banks
 * a donor can give at. That list carries the same facility data the public
 * pages publish, plus the public contact details and, when the donor's home
 * barangay is known, the approximate distance to each one.
 *
 * Every scarcity decision is delegated to {@see FacilityScarcity}, which is the
 * same service the Filament configuration and peer views already use. A second
 * derivation of R5.4's threshold rule would be a second thing to keep in step
 * with the requirement, and the public page would eventually disagree with the
 * staff surface it is meant to mirror.
 *
 * Only ACTIVE facilities are in scope, on both pages. A suspended or decommissioned
 * facility is absent from discovery *and* its detail route 404s - otherwise
 * hiding it from the list while leaving the direct link open would be no hiding
 * at all.
 *
 * No unit field is ever projected. The unit is counted by
 * {@see InventoryAvailability} and its row never leaves the database; there is
 * no serial number, donor, expiration or screening result on this payload
 * because there is no field here that could carry one.
 *
 * @phpstan-type FacilityCard array{
 *     slug: string,
 *     name: string,
 *     logo_url: ?string,
 *     initials: string,
 *     kind: string,
 *     address: ?string,
 *     maps_query: string,
 *     hours_today: string,
 *     phone_number: ?string
 * }
 * @phpstan-type FacilityContact array{kind: string, value: string}
 * @phpstan-type OpeningHours array{day: string, is_24h: bool, open: ?string, close: ?string}
 * @phpstan-type FacilityDetail array{
 *     slug: string,
 *     name: string,
 *     logo_url: ?string,
 *     initials: string,
 *     kind: string,
 *     accepts_donations: bool,
 *     address: ?string,
 *     work_days_and_hrs: list<OpeningHours>,
 *     donation_days_and_hrs: list<OpeningHours>,
 *     maps_query: string,
 *     contacts: list<FacilityContact>,
 *     scarcity: list<array{label: string, text: string, critical: bool, alert: bool}>,
 *     scarcity_groups: list<array{blood_type: string, critical: bool, components: list<array{component: string, units: ?int, text: string, critical: bool, alert: bool}>}>
 * }
 */
class PublicFacilityRead
{
    public function __construct(
        private readonly FacilityScarcity $scarcity,
    ) {}

    /**
     * The public directory: active facilities, alphabetically.
     *
     * Discovery only - no scarcity. R5.4-EX1 makes a combination at zero always
     * report, so any summary computed here would read "every blood type is low"
     * for a facility holding nothing in 31 of its 32 combinations:
     * arithmetically true and completely useless to someone deciding where to
     * travel. The per-combination grid is on the detail page, which has room to
     * show all of it honestly.
     *
     * Unpaginated on purpose. Ormoc has a handful of registered facilities, and
     * a paginator here would put a "showing N of M" count and a name search in
     * front of the visitor that were silently scoped to one page: the second
     * page unreachable, the total wrong, the search matching a slice. Every
     * facility fits, so the whole list is the list.
     *
     * @return list<FacilityCard>
     */
    public function directory(): array
    {
        return BsfVerified::query()
            ->where('status', BsfStatus::Active->value)
            ->orderBy('display_name')
            ->with(['contacts' => $this->publicContacts()])
            ->get()
            ->map(fn (BsfVerified $facility): array => $this->card($facility))
            ->all();
    }

    /**
     * Blood banks only: a blood station cannot record donations (R5.3), so it
     * is not a place a donor can give. Same card shape as the directory, so
     * the donor home and the public page cannot disagree about a facility.
     *
     * @param  array{latitude: float, longitude: float}|null  $origin
     * @return list<FacilityCard&array{contacts: list<FacilityContact>, distance_km: ?float, donation_days_and_hrs: list<OpeningHours>}>
     */
    public function donationSites(?array $origin = null): array
    {
        $query = BsfVerified::query()
            ->where('status', BsfStatus::Active->value)
            ->where('kind', BsfKind::BloodBank)
            ->with(['contacts' => $this->publicContacts()]);

        if ($origin === null) {
            $query->orderBy('display_name');
        } else {
            // R3.4: sorting on distance is a server-side concern. A facility
            // with no pin has no distance, so it sorts after the ones that do.
            [$distance, $bindings] = GeoSql::distanceKm('latitude', 'longitude', $origin['latitude'], $origin['longitude']);

            $query->orderByRaw('(latitude = 0 OR longitude = 0) DESC')
                ->orderByRaw($distance, $bindings)
                ->orderBy('display_name');
        }

        return $query->get()
            ->map(fn (BsfVerified $facility): array => [
                ...$this->card($facility),
                'contacts' => $this->contacts($facility),
                'distance_km' => $this->distanceKm($facility, $origin),
                'donation_days_and_hrs' => $this->hours($facility->donation_days_and_hrs),
            ])
            ->all();
    }

    /**
     * The straight-line distance to a facility, or null when either end has no
     * usable coordinates (R3.4).
     *
     * @param  array{latitude: float, longitude: float}|null  $origin
     */
    private function distanceKm(BsfVerified $facility, ?array $origin): ?float
    {
        if ($origin === null || ! Geo::hasPin((float) $facility->latitude, (float) $facility->longitude)) {
            return null;
        }

        return BarangayReference::distanceKm(
            $origin['latitude'],
            $origin['longitude'],
            (float) $facility->latitude,
            (float) $facility->longitude,
        );
    }

    /**
     * R3.7: the contacts a facility shows to the public.
     *
     * Only a verified contact counts, and only an email address or a phone
     * number: those are the two kinds a donor can act on. The collection lives
     * in one method so the facility's public page and the donor's donation
     * location list cannot disagree about which contacts are public.
     *
     * The rule is applied here as well as in the eager load, so a facility
     * that was not eager loaded cannot put an unverified contact in front of
     * the public.
     *
     * @return list<FacilityContact>
     */
    private function contacts(BsfVerified $facility): array
    {
        return $facility->contacts
            ->filter(fn (BsfContact $contact): bool => $contact->verified_at !== null
                && $contact->contact !== null
                && in_array($contact->kind?->value, [ContactKind::Email->value, ContactKind::PhoneNumber->value], true))
            // Sorted on the stored value, not on the enum: PHP compares two
            // enum instances by their declaration order, which is not the
            // order the column holds.
            ->sortBy([
                fn (BsfContact $contact): string => $contact->kind?->value ?? '',
                fn (BsfContact $contact): string => (string) $contact->contact,
            ])
            ->values()
            ->map(fn (BsfContact $contact): array => [
                'kind' => $contact->kind->value,
                'value' => $contact->contact,
            ])
            ->all();
    }

    /**
     * The contact constraint, eager loaded so a list of facilities does not
     * run a query per facility.
     *
     * @return Closure(HasMany): HasMany
     */
    private function publicContacts(): Closure
    {
        return fn (HasMany $query): HasMany => $query
            ->whereNotNull('verified_at')
            ->whereNotNull('contact')
            ->whereIn('kind', [ContactKind::Email->value, ContactKind::PhoneNumber->value])
            ->orderBy('kind')
            ->orderBy('contact');
    }

    /**
     * @return FacilityCard
     */
    private function card(BsfVerified $facility): array
    {
        return [
            'slug' => (string) $facility->slug,
            'name' => $facility->display_name,
            // B99: the mark, so every card and page can draw the facility the same way.
            'logo_url' => $facility->logoUrl,
            'initials' => $facility->initials(),
            'kind' => $facility->kind->getLabel(),
            'address' => $facility->complete_address ?: null,
            'maps_query' => $this->mapsQuery($facility),
            'hours_today' => $this->todayHours($facility->kind === BsfKind::BloodBank
                ? $facility->donation_days_and_hrs
                : $facility->work_days_and_hrs),
            'phone_number' => collect($this->contacts($facility))->firstWhere('kind', ContactKind::PhoneNumber->value)['value'] ?? null,
        ];
    }

    /**
     * Published hours for the Philippine date, including an overnight carryover.
     * This describes the weekly schedule, not live availability or holiday hours.
     */
    private function todayHours(mixed $schedule): string
    {
        $rows = collect($this->hours($schedule));

        if ($rows->isEmpty()) {
            return 'Hours not listed';
        }

        $today = now('Asia/Manila');
        $yesterday = $today->copy()->subDay()->englishDayOfWeek;
        $current = $rows->firstWhere('day', $today->englishDayOfWeek);
        $previous = $rows->firstWhere('day', $yesterday);
        $lines = [];
        $clock = fn (string $time): string => Carbon::parse($time, 'Asia/Manila')->format('g:i A');

        if ($previous !== null && ! $previous['is_24h'] && $previous['open'] !== null && $previous['close'] !== null
            && $previous['close'] < $previous['open'] && substr($previous['close'], 0, 5) !== '00:00') {
            $lines[] = 'Until '.$clock($previous['close']).' (from '.$yesterday.')';
        }

        if ($current !== null) {
            if ($current['is_24h']) {
                return '24 hours';
            }

            if ($current['open'] === null || $current['close'] === null) {
                return 'Hours not listed';
            }

            $lines[] = $clock($current['open']).' – '.$clock($current['close'])
                .($current['close'] < $current['open'] ? ' (next day)' : '');
        }

        return $lines === [] ? 'Not scheduled today' : implode('; ', $lines);
    }

    /**
     * One facility, or null when it is unknown or not active.
     *
     * Null for both cases rather than differing, so the route cannot be used to
     * discover which facility slugs exist but are hidden.
     *
     * @return FacilityDetail|null
     */
    public function find(string $slug): ?array
    {
        $facility = BsfVerified::query()
            ->where('slug', $slug)
            ->where('status', BsfStatus::Active->value)
            ->with(['contacts' => $this->publicContacts()])
            ->first();

        if ($facility === null) {
            return null;
        }

        $labels = $this->scarcity->labelsFor($facility, facilityFacing: false);

        return [
            'slug' => (string) $facility->slug,
            'name' => $facility->display_name,
            'logo_url' => $facility->logoUrl,
            'initials' => $facility->initials(),
            'kind' => $facility->kind->getLabel(),
            // R3.1: a blood bank takes donations and a blood station does not.
            'accepts_donations' => $facility->kind === BsfKind::BloodBank,
            'address' => $facility->complete_address ?: null,
            'work_days_and_hrs' => $this->hours($facility->work_days_and_hrs),
            // A BLOOD_STATION cannot record donations (R5.3), so its column is
            // null and this arrives empty. The detail view keys its "accepting
            // donations" line off the length rather than off the facility kind,
            // so a station with nothing recorded simply does not claim to.
            'donation_days_and_hrs' => $this->hours($facility->donation_days_and_hrs),
            'maps_query' => $this->mapsQuery($facility),
            'contacts' => $this->contacts($facility),
            // Only the combinations that actually have something to say. Above
            // the threshold with no public-view opt-in there is nothing, and
            // saying nothing is R5.4's rule rather than a display choice.
            //
            // `critical` travels with the text because the page has to
            // distinguish a stockout from a healthy stock, and recovering that
            // from the English sentence would break the moment the wording is
            // reworded.
            'scarcity' => $this->rows($labels),
            // B188: the same lines, a card to a blood type. The flat list stays for the donor API and the app.
            'scarcity_groups' => $this->groups($labels),
        ];
    }

    /**
     * The labelled combinations, ready to render.
     *
     * `text()` is nullable: ScarcityLabel models "nothing to say" as a null
     * label rather than an empty string, so those are dropped here instead of
     * reaching the page as blank rows.
     *
     * @param  Collection<string, ScarcityLabel>  $labels
     * @return list<array{label: string, text: string, critical: bool, alert: bool}>
     */
    private function rows(Collection $labels): array
    {
        return $labels
            ->map(function (ScarcityLabel $scarcity, string $combinationKey): ?array {
                $text = $scarcity->text();

                if ($text === null) {
                    return null;
                }

                [$type, $rhFactor, $component] = array_pad(explode('|', $combinationKey), 3, '');

                return [
                    'label' => BsfScarcityThreshold::combinationLabelFor($type, $rhFactor, $component),
                    'text' => $text,
                    'critical' => $scarcity->critical,
                    // False for "N units available" (alerts off, figures public): stock, not a need.
                    'alert' => $scarcity->alert,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * The labelled combinations as one card to a blood type (B188): its components, each with the wording and the units
     * the flat list gives it, the critical ones first, and the card critical when any component is.
     *
     * A blood type with nothing to say has no card, and a component with nothing to say no line, for the same reason
     * `rows()` drops a null label.
     *
     * @param  Collection<string, ScarcityLabel>  $labels
     * @return list<array{blood_type: string, critical: bool, components: list<array{component: string, units: ?int, text: string, critical: bool, alert: bool}>}>
     */
    private function groups(Collection $labels): array
    {
        return $labels
            ->map(function (ScarcityLabel $scarcity, string $combinationKey): ?array {
                $text = $scarcity->text();

                if ($text === null) {
                    return null;
                }

                [$type, $rhFactor, $component] = array_pad(explode('|', $combinationKey), 3, '');

                return [
                    'blood_type' => $type.($rhFactor === 'POSITIVE' ? '+' : '-'),
                    'component' => BloodComponent::tryFrom($component)?->getLabel() ?? $component,
                    'units' => $scarcity->quantity,
                    'text' => $text,
                    'critical' => $scarcity->critical,
                    'alert' => $scarcity->alert,
                ];
            })
            ->filter()
            ->groupBy('blood_type')
            ->map(fn (Collection $lines, string $bloodType): array => [
                'blood_type' => $bloodType,
                'critical' => $lines->contains('critical', true),
                'components' => $lines
                    ->sortBy(fn (array $line): int => $line['critical'] ? 0 : 1)
                    ->map(fn (array $line): array => [
                        'component' => $line['component'],
                        'units' => $line['units'],
                        'text' => $line['text'],
                        'critical' => $line['critical'],
                        'alert' => $line['alert'],
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * A staff-editable schedule, narrowed to the fields the public page shows.
     *
     * The column is free-form JSON written by the Filament schedule editor, so
     * projecting it verbatim would put whatever keys an administrator saved into
     * a public payload. Only the four the page renders are carried across.
     *
     * @return list<OpeningHours>
     */
    private function hours(mixed $schedule): array
    {
        return collect((array) ($schedule ?? []))
            ->filter(fn ($row): bool => is_array($row) && isset($row['day']))
            ->map(fn (array $row): array => [
                'day' => (string) $row['day'],
                'is_24h' => (bool) ($row['is_24h'] ?? false),
                'open' => isset($row['open']) ? (string) $row['open'] : null,
                'close' => isset($row['close']) ? (string) $row['close'] : null,
            ])
            ->values()
            ->all();
    }

    /**
     * R3.6's external map target.
     *
     * Prefers the facility's own pin, but treats 0/0 as no pin at all: that is
     * what an unset coordinate pair decodes to, and linking to it would send
     * someone to the middle of the Atlantic rather than to a fallback.
     */
    private function mapsQuery(BsfVerified $facility): string
    {
        $hasPin = (float) $facility->latitude !== 0.0 || (float) $facility->longitude !== 0.0;

        return $hasPin
            ? sprintf('%F,%F', $facility->latitude, $facility->longitude)
            : (string) $facility->complete_address;
    }
}
