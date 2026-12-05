<?php

namespace App\Filament\Forms;

use App\Enums\PersonnelKind;
use App\Services\FacilityPersonnelDirectory;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Validation\ValidationException;

/**
 * R3.8, R5.1 (drafted, B166): the person who did a step, or the physician who ordered a request: chosen from the facility's own list,
 * or added there without leaving the form.
 *
 * A searchable choice over the list, given to the browser with the form so nothing is asked of the server while staff type. A
 * person who is not there is added in a window with the four name parts (any staff member may add one), and is chosen once added.
 * The field starts empty: the person recording is seldom the one named. The value is the person's choice token (the directory
 * reads it), and the server still decides who that is when the form is saved.
 */
final class PersonnelSelect
{
    /**
     * @param  int|string  $bsfVerifiedId  the facility whose list it is
     * @param  PersonnelKind|null  $kind  Physician for the physicians' list; null for everyone, as the steps of a donation take
     */
    public static function make(string $name, int|string $bsfVerifiedId, ?PersonnelKind $kind = null): Select
    {
        $physician = $kind === PersonnelKind::Physician;

        return Select::make($name)
            ->options(fn (): array => app(FacilityPersonnelDirectory::class)->options($bsfVerifiedId, $kind))
            ->searchable()
            ->placeholder($physician ? 'Search the physicians' : 'Search the list')
            ->noOptionsMessage($physician ? 'No physician on the list yet. Add one.' : 'No one on the list yet. Add one.')
            ->createOptionModalHeading($physician ? 'Add a physician' : 'Add a person')
            ->createOptionForm(PersonNameFields::make())
            ->createOptionAction(fn ($action) => $action->modalSubmitActionLabel('Add'))
            ->createOptionUsing(function (array $data) use ($bsfVerifiedId, $kind, $name): string {
                $staff = Filament::auth()->user()->bsfStaffAccount;

                try {
                    $person = app(FacilityPersonnelDirectory::class)->add($bsfVerifiedId, $data, $staff, $kind ?? PersonnelKind::Other, $name);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(['data.'.$name => collect($exception->errors())->flatten()->first()]);
                }

                return 'p:'.$person->getKey();
            })
            ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($bsfVerifiedId, $kind): void {
                // A choice that is not on the list (a stale tab, a made-up value) is refused before anything is saved.
                if (filled($value) && ! array_key_exists((string) $value, app(FacilityPersonnelDirectory::class)->options($bsfVerifiedId, $kind))) {
                    $fail($kind === PersonnelKind::Physician ? 'Choose a physician from the list.' : 'Choose a person from the list.');
                }
            });
    }
}
