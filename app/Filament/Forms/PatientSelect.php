<?php

namespace App\Filament\Forms;

use App\Services\PatientDirectory;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * R5.6 (drafted, B166): the patient a blood request is for: chosen from the facility's own list, or added there without leaving the
 * form.
 *
 * The list is searched on the server as staff type, because a facility's patients grow over years and the browser cannot hold them
 * all; only the first few matches come back, each labelled with the sex and birthdate that tell two people of one name apart. A
 * patient who is not there is added in a window with the four name parts, the sex and the birthdate (any staff member may add) and
 * is chosen once added. The field starts empty. The value is the patient's id, and the server still decides who that is when the
 * form is saved.
 */
final class PatientSelect
{
    /**
     * @param  bool  $remembersBloodTypes  the page keeps each patient found in a search with their blood type (`rememberPatientBloodTypes`), so
     *                                     the browser can fill in the type the moment one is chosen, with nothing sent to the server
     */
    public static function make(string $name, int|string $bsfVerifiedId, bool $remembersBloodTypes = false): Select
    {
        return Select::make($name)
            ->searchable()
            ->searchDebounce(400)
            ->searchPrompt('Type the patient\'s name')
            ->noSearchResultsMessage('No patient with that name. Add one.')
            ->placeholder('Search by name')
            ->getSearchResultsUsing(function (string $search, Component $livewire) use ($bsfVerifiedId, $remembersBloodTypes): array {
                $found = app(PatientDirectory::class)->search($bsfVerifiedId, $search);

                if ($remembersBloodTypes && method_exists($livewire, 'rememberPatientBloodTypes')) {
                    $livewire->rememberPatientBloodTypes(array_keys($found));
                }

                return $found;
            })
            ->getOptionLabelUsing(fn (mixed $value): ?string => filled($value) ? app(PatientDirectory::class)->labelOf($bsfVerifiedId, $value) : null)
            ->createOptionModalHeading('Add a patient')
            ->createOptionForm(PatientFields::make())
            ->createOptionAction(fn ($action) => $action->modalSubmitActionLabel('Add'))
            ->createOptionUsing(function (array $data) use ($bsfVerifiedId, $name): string {
                $staff = Filament::auth()->user()->bsfStaffAccount;

                try {
                    $patient = app(PatientDirectory::class)->add($bsfVerifiedId, $data, $staff, $name);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(['data.'.$name => collect($exception->errors())->flatten()->first()]);
                }

                return (string) $patient->getKey();
            })
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($bsfVerifiedId): void {
                // A choice that is not a patient of the facility (a stale tab, a made-up value) is refused before anything is saved.
                if (filled($value) && app(PatientDirectory::class)->labelOf($bsfVerifiedId, $value) === null) {
                    $fail('Choose a patient from the list.');
                }
            });
    }
}
