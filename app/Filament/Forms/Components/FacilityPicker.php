<?php

namespace App\Filament\Forms\Components;

use App\Actions\CreateUnverifiedFacilityAction;
use App\Filament\FacilityMark;
use App\Models\BloodServiceFacility;
use App\Models\BsfVerified;
use App\Services\Donations\DonationTargetService;
use App\Services\Facilities\FacilityNameMatcher;
use App\Support\FacilityNameKey;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * R3.2 — the one place staff pick an outside facility, or add one.
 *
 * A searchable select over every facility, verified and unverified, that finds
 * near spellings as well as names containing the typed text, and offers "add"
 * when the facility is not there. Adding goes through
 * {@see CreateUnverifiedFacilityAction}, the same guarded action as the
 * Unverified facilities page, so the rules cannot drift between entry points:
 * an exact duplicate is refused, and a look-alike is held until the staff member
 * says it is a different facility.
 *
 * The select stores `blood_service_facilities.id`, which is what units and
 * attempts reference whichever kind the facility is.
 */
final class FacilityPicker
{
    public static function make(string $name = 'source_bsf_id'): Select
    {
        return Select::make($name)
            ->label('Facility')
            ->searchable()
            // B99: each option is the facility's mark and name.
            ->allowHtml()
            ->options(fn (): array => self::labelled(app(FacilityNameMatcher::class)->listing(30)))
            ->getSearchResultsUsing(fn (string $search): array => self::labelled(app(FacilityNameMatcher::class)->search($search, 15)))
            ->getOptionLabelUsing(fn (mixed $value): ?string => self::labelFor($value))
            ->noSearchResultsMessage('No facility matches. Add it as an unverified facility.')
            ->createOptionModalHeading('Add an unverified facility')
            ->createOptionForm([
                TextInput::make('full_name')
                    ->label('Facility name')
                    ->required()
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->rules([
                        fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            if (self::exists((string) $value)) {
                                $fail('A facility with this name already exists. Pick it from the list.');

                                return;
                            }

                            if (! (bool) $get('confirmed_distinct') && self::similarTo((string) $value)->isNotEmpty()) {
                                $fail('This looks like an existing facility. Confirm it is a different one below.');
                            }
                        },
                    ]),

                Checkbox::make('confirmed_distinct')
                    ->label(fn (Get $get): string => 'This is a different facility from: '
                        .self::similarTo((string) $get('full_name'))->pluck('name')->implode(', '))
                    // An exact match cannot be confirmed past; only a look-alike can.
                    ->visible(fn (Get $get): bool => ! self::exists((string) $get('full_name'))
                        && self::similarTo((string) $get('full_name'))->isNotEmpty()),
            ])
            ->createOptionUsing(function (array $data): int {
                $staff = Filament::auth()->user()?->bsfStaffAccount;

                if ($staff === null) {
                    throw new \LogicException('Only facility staff add unverified facilities.');
                }

                try {
                    $created = app(CreateUnverifiedFacilityAction::class)->handle(
                        (string) $data['full_name'],
                        $staff,
                        (bool) ($data['confirmed_distinct'] ?? false),
                    );
                } catch (ValidationException $exception) {
                    // The form rule normally catches these first; this is the
                    // backstop for a race or a direct call.
                    Notification::make()->danger()->title('Unable to add')
                        ->body(collect($exception->errors())->flatten()->first())->send();

                    throw new Halt;
                }

                return (int) $created->bsf_id;
            });
    }

    /**
     * R4.1/R4.2.7: the picker for a facility something is set aside for: a destination (a verified facility that is not
     * decommissioned, or an unverified one), never this facility, or with `$unverifiedOnly` only the unverified ones, which
     * is where a paper request comes from. Adding a facility in place is kept.
     */
    public static function destination(string $name, bool $unverifiedOnly = false): Select
    {
        $keep = function (Collection $matches) use ($unverifiedOnly): Collection {
            $allowed = app(DonationTargetService::class)->destinationFacilities()
                ->when(Filament::getTenant() !== null, fn ($query) => $query->whereKeyNot(Filament::getTenant()->bsf_id))
                ->pluck('blood_service_facilities.id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            return $matches
                ->filter(fn (array $match): bool => in_array($match['id'], $allowed, true) && (! $unverifiedOnly || ! $match['verified']))
                ->values();
        };

        return self::make($name)
            ->options(fn (): array => self::labelled($keep(app(FacilityNameMatcher::class)->listing(500))->take(30)))
            ->getSearchResultsUsing(fn (string $search): array => self::labelled($keep(app(FacilityNameMatcher::class)->search($search, 60))->take(15)))
            ->noSearchResultsMessage($unverifiedOnly
                ? 'No unverified facility matches. Add it as one.'
                : 'No facility matches. Add it as an unverified facility.');
    }

    /** The same name, whatever its case, accents or punctuation, is already a facility. */
    private static function exists(string $name): bool
    {
        return FacilityNameKey::for($name) !== ''
            && BloodServiceFacility::query()->where('name_key', FacilityNameKey::for($name))->exists();
    }

    /**
     * @return Collection<int, array{id: int, name: string, verified: bool, score: float}>
     */
    private static function similarTo(string $name): Collection
    {
        return trim($name) === ''
            ? collect()
            : app(FacilityNameMatcher::class)->likelyDuplicates($name);
    }

    /**
     * @param  Collection<int, array{id: int, name: string, verified: bool, score: float}>  $matches
     * @return array<int, string>
     */
    private static function labelled(Collection $matches): array
    {
        // One read for the logos of the verified ones, not one for each option.
        $verified = BsfVerified::query()
            ->whereIn('bsf_id', $matches->where('verified', true)->pluck('id')->all())
            ->get()
            ->keyBy('bsf_id');

        return $matches
            ->mapWithKeys(fn (array $m): array => [$m['id'] => self::label($m['name'], $m['verified'], $verified->get($m['id']))])
            ->all();
    }

    /** B99: the option is the facility's mark and name, with "(unverified)" after one that is not. HTML: the select allows it. */
    private static function label(string $name, bool $verified, ?BsfVerified $facility = null): string
    {
        $mark = FacilityMark::draw($name, $facility?->logoUrl, $facility?->initials() ?? BsfVerified::initialsOf($name), FacilityMark::SMALL)->toHtml();

        return $mark.($verified ? '' : e(' (unverified)'));
    }

    private static function labelFor(mixed $value): ?string
    {
        $facility = BloodServiceFacility::query()
            ->with(['verified'])
            ->find($value);

        return $facility === null ? null : self::label((string) $facility->display_name, $facility->verified !== null, $facility->verified);
    }
}
