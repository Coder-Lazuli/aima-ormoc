<?php

namespace App\Filament\Facility\Resources\BloodRequests\Pages;

use App\Actions\EditBloodRequestAction;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Forms\BloodRequestFields;
use App\Filament\Forms\PatientSelect;
use App\Filament\Forms\PersonNameInput;
use App\Models\BloodRequest;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\RequestActionReasons;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * R2.7, R5.1, R5.6 (drafted, B175): edit a request: the physician, the patient, the blood type and the emergency flag, in one form
 * (EditBloodRequestAction). The units are not here; they are the request's Requested units tab.
 *
 * A field that cannot change now stays on the form, disabled, and says why under it (the blood type once a unit is linked or the
 * request is published, the emergency flag of a closed request); the patient and the physician can always be corrected. A paper
 * request is edited for its two names only. Choosing another patient does not touch the blood type, unlike when a request is recorded.
 *
 * Opened from the request's page (`?request=`).
 *
 * @property-read Schema $form
 */
class EditBloodRequest extends Page
{
    protected static string $resource = BloodRequestResource::class;

    protected string $view = 'filament.form-page';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Edit request';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** The request the page was opened for. */
    public ?string $requestId = null;

    /** The request's version when the page read it, so a change made by someone else in the meantime is not overwritten. */
    public int $version = 0;

    public function mount(): void
    {
        abort_unless(BloodRequestResource::canViewAny(), 403);

        $request = filled(request()->query('request')) ? BloodRequestResource::getEloquentQuery()->find((string) request()->query('request')) : null;

        abort_if($request === null, 404);
        abort_unless(Filament::auth()->user()?->can('edit', $request) ?? false, 403);

        $this->requestId = (string) $request->getKey();
        $this->version = (int) $request->version;

        $this->form->fill([
            'is_emergency' => (bool) $request->is_emergency,
            // An own request's physician and patient are chosen from the lists; a paper request's are the names typed.
            'physician' => $request->physician_personnel_id !== null ? 'p:'.$request->physician_personnel_id : $request->physician,
            'patient' => $request->patient_id,
            'patient_name' => $request->patient_name,
            'blood_type' => $request->blood_type.'|'.$request->rh_factor,
        ]);
    }

    private function request(): ?BloodRequest
    {
        return $this->requestId === null ? null : BloodRequestResource::getEloquentQuery()->find($this->requestId);
    }

    /** @return array<int|string, string> */
    public function getBreadcrumbs(): array
    {
        $request = $this->request();

        return $request === null ? [] : BloodRequestResource::wizardBreadcrumbs($request, 'Edit');
    }

    public function form(Schema $schema): Schema
    {
        $request = $this->request();
        $paper = $request?->from_unverified_bsf_id !== null;
        $bsf = (int) Filament::getTenant()?->getKey();
        $emergencyReason = $request === null ? null : RequestActionReasons::emergency($request);
        $typeReason = $request === null ? null : RequestActionReasons::bloodType($request);

        return $schema
            ->components([
                Form::make([
                    ...($paper ? [] : [
                        Section::make('Priority')
                            ->schema([
                                BloodRequestFields::emergency()
                                    ->disabled($emergencyReason !== null)
                                    ->helperText($emergencyReason ?? 'Presentation and prioritization only. This changes no part of how the request is matched or filled, and it fires no additional notification.'),
                            ]),
                    ]),

                    Section::make('Physician')
                        ->description('The physician who ordered this request.')
                        ->schema([
                            $paper
                                ? PersonNameInput::make('physician')->label('Physician')->required()->maxLength(255)
                                : BloodRequestFields::physician($bsf),
                        ]),

                    Section::make('Patient')
                        ->description('For a mistyped patient, or a request made for the wrong one.')
                        ->schema([
                            $paper
                                ? PersonNameInput::make('patient_name')
                                    ->label('Patient name')
                                    ->helperText('First, middle and last name, e.g. MARIA SANTOS CRUZ.')
                                    ->required()
                                    ->maxLength(255)
                                : PatientSelect::make('patient', $bsf)->label('Patient')->required(),
                        ]),

                    ...($paper ? [] : [
                        Section::make('Blood')
                            ->description('A slot matches on type, Rh factor, and component exactly.')
                            ->schema([
                                BloodRequestFields::bloodType()
                                    ->disabled($typeReason !== null)
                                    ->helperText($typeReason),
                            ]),
                    ]),
                ])
                    ->livewireSubmitHandler('submit')
                    ->footer([
                        Actions::make([
                            Action::make('submit')
                                ->label('Save changes')
                                ->submit('submit'),
                        ]),
                    ]),
            ])
            ->statePath('data');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Back to the request')
                ->link()
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(fn (): string => BloodRequestResource::getUrl('view', ['record' => $this->requestId])),
        ];
    }

    public function submit(): void
    {
        $request = $this->request();

        abort_if($request === null, 404);

        $data = $this->form->getState();

        // Type and Rh are chosen together; the action takes them apart. A disabled field is not sent.
        if (isset($data['blood_type'])) {
            [$data['blood_type'], $data['rh_factor']] = explode('|', (string) $data['blood_type']);
        }

        try {
            $edited = app(EditBloodRequestAction::class)->handle($request, self::actor(), $data, $this->version);
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title('Unable to edit the request')->body($exception->getMessage())->send();

            $this->redirect(BloodRequestResource::getUrl('view', ['record' => $request->getKey()]));

            return;
        } catch (ValidationException $exception) {
            if (array_key_exists('version', $exception->errors())) {
                Notification::make()->danger()->title('Unable to edit the request')->body((string) collect($exception->errors()['version'])->first())->send();

                $this->redirect(BloodRequestResource::getUrl('edit', ['request' => $request->getKey()]));

                return;
            }

            // The action names a field by its own name; the form's fields are under `data`, where Filament highlights the field in place.
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => ['data.'.$field => $messages])
                ->all());
        }

        Notification::make()
            ->success()
            ->title((int) $edited->version === $this->version ? 'Nothing was changed' : 'Request updated')
            ->send();

        $this->redirect(BloodRequestResource::getUrl('view', ['record' => $edited->getKey()]));
    }

    private static function actor(): BsfStaffAccount
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        if ($staff === null) {
            throw new \LogicException('No BSF staff account is available for the current user.');
        }

        return $staff;
    }
}
