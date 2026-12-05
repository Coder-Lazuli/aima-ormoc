<?php

namespace App\Filament\Facility\Resources\BloodUnits\Pages;

use App\Actions\AddUnitFromOutsideAction;
use App\Actions\ReceiveTransferredUnitAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitSchema;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\ExternalUnitMatcher;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.9: add a unit that was never collected or processed inside this system.
 *
 * A Page rather than a CreateRecord because the unit is not a plain model
 * insert - AddUnitFromOutsideAction owns the whole transaction (unit row plus
 * its single ADDED domain-log row, with the attestation gate and the
 * already-expired check inside it), and the form should not be able to bypass
 * any of that.
 *
 * @property-read Schema $form
 */
class CreateBloodUnit extends Page
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = BloodUnitResource::class;

    protected string $view = 'filament.form-page';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Add an external unit';

    /**
     * @var array<string, mixed> | null
     */
    public ?array $data = [];

    /** identify (find the unit), reentry (it is coming back) or new (enter it). */
    public string $step = 'identify';

    /** A plain serial number the unit arrived with, carried into the new unit. */
    public ?string $outsideSerial = null;

    /** The label found at the identify step, carried into the new unit. */
    public ?string $din = null;

    public ?string $productCode = null;

    /** The serial number of the unit being re-entered. */
    public ?string $reentrySerial = null;

    public function mount(): void
    {
        abort_unless(BloodUnitResource::canAddFromOutside(), 403);

        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make(BloodUnitSchema::createForm())
                    ->livewireSubmitHandler('submit')
                    ->footer([
                        Actions::make([
                            Action::make('lookUp')
                                ->label('Look up')
                                ->visible(fn (): bool => $this->step === 'identify')
                                ->action('lookUp'),
                            Action::make('confirmReentry')
                                ->label('Confirm return')
                                ->visible(fn (): bool => $this->step === 'reentry')
                                ->action('confirmReentry'),
                            Action::make('startOver')
                                ->label('Back')
                                ->color('gray')
                                ->visible(fn (): bool => $this->step !== 'identify')
                                ->action('startOver'),
                            Action::make('submit')
                                ->label('Add blood unit')
                                ->visible(fn (): bool => $this->step === 'new')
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
                ->label('Back to blood units')
                ->link()
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(BloodUnitResource::getUrl('index')),
        ];
    }

    /**
     * R4.2.9: before anything is typed, find out whether the system already
     * knows this unit. Known and out of the system: it is a return, shown
     * filled in with only its volume open. Known and still in the system:
     * refused. Not known: a new unit, carrying the number that was entered.
     */
    public function lookUp(): void
    {
        $data = $this->form->getState();
        $by = (string) ($data['identified_by'] ?? 'serial');
        $matcher = app(ExternalUnitMatcher::class);

        $this->resetErrorBag();

        if ($by === 'serial') {
            $value = trim((string) $data['serial_lookup']);
            $unit = $matcher->bySerial($value);

            if ($unit === null) {
                // A DIN typed as a serial number would otherwise become a
                // second record of the same bag, stored under the wrong kind.
                if ($matcher->isKnownDin($value)) {
                    $this->addError('data.serial_lookup', 'This is a DIN. Choose "A DIN and product code" and enter its product code.');

                    return;
                }

                $this->outsideSerial = $value;
                $this->din = null;
                $this->productCode = null;
                $this->step = 'new';

                return;
            }
        } else {
            $unit = $matcher->byLabel((string) $data['external_din'], (string) $data['external_product_code']);

            if ($unit === null) {
                // R8.1: a DIN that is already someone's serial number would be read two ways by the scan.
                if ($matcher->isKnownSerial((string) $data['external_din'])) {
                    $this->addError('data.external_din', 'This number is already a serial number on another unit, so a scan could not tell them apart.');

                    return;
                }

                $this->outsideSerial = null;
                $this->din = trim((string) $data['external_din']);
                $this->productCode = trim((string) $data['external_product_code']);
                $this->step = 'new';

                return;
            }
        }

        if (! $matcher->canReenter($unit)) {
            $this->addError($by === 'serial' ? 'data.serial_lookup' : 'data.external_din', 'This unit is already in the system, so it cannot be added again.');

            return;
        }

        $this->showReturn($unit);
    }

    /** Fills the form from the unit on record, so only the volume is left to state. */
    private function showReturn(BloodUnit $unit): void
    {
        $this->reentrySerial = (string) $unit->getKey();
        $this->outsideSerial = $unit->external_serial_number;
        $this->din = $unit->external_din;
        $this->productCode = $unit->external_product_code;

        $type = (string) ($unit->type->value ?? $unit->type);
        $rh = (string) ($unit->rh_factor->value ?? $unit->rh_factor);

        $this->form->fill([
            'blood_type' => $type.($rh === 'POSITIVE' ? '+' : '-'),
            'component' => (string) ($unit->component->value ?? $unit->component),
            'anticoagulant' => (string) ($unit->anticoagulant->value ?? $unit->anticoagulant),
            'additive_solution' => $unit->additive_solution,
            'source_bsf_id' => $unit->source_bsf_id,
            'collection' => $unit->collection,
            'expiration' => $unit->expiration,
            'max_approx_volume_ml' => $unit->max_approx_volume_ml,
            'current_approx_volume_ml' => $unit->current_approx_volume_ml,
            'min_temp_c' => $unit->min_temp_c,
            'max_temp_c' => $unit->max_temp_c,
        ]);

        $this->step = 'reentry';
    }

    public function startOver(): void
    {
        $this->step = 'identify';
        $this->outsideSerial = null;
        $this->din = null;
        $this->productCode = null;
        $this->reentrySerial = null;
        $this->form->fill();
        $this->resetErrorBag();
    }

    /** What the unit was holding when it left: the most it can be holding now. */
    public function reentryMaxVolume(): ?int
    {
        $unit = $this->reentrySerial === null ? null : BloodUnit::query()->find($this->reentrySerial);

        return $unit === null ? null : (int) $unit->current_approx_volume_ml;
    }

    /** A unit that left before its screening was recorded asks for the non-reactive attestation on its return (R4.2.9). */
    public function reentryNeedsAttestation(): bool
    {
        $unit = $this->reentrySerial === null ? null : BloodUnit::query()->find($this->reentrySerial);

        return $unit !== null && $unit->final_screened_at === null;
    }

    /** Records the return through the existing re-entry path (R4.2.7). */
    public function confirmReentry(): void
    {
        $unit = BloodUnit::query()->findOrFail($this->reentrySerial);
        $staff = self::actor();

        // Only the volume is open on a return; the locked fields are not
        // part of the state, so this validates just that one field.
        $state = $this->form->getState();
        $volume = (int) $state['current_approx_volume_ml'];

        try {
            $unit = app(ReceiveTransferredUnitAction::class)->handle(
                $unit,
                $staff->bsfVerified,
                $staff,
                currentVolumeMl: $volume,
                notes: $state['notes'] ?? null,
                nonReactiveConfirmed: (bool) ($state['non_reactive_confirmed'] ?? false),
            );
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError('data.'.$field, (string) collect($messages)->first());
            }

            return;
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title('Unable to record the return')
                ->body($exception->getMessage())->send();

            return;
        }

        Notification::make()
            ->success()
            ->title('Blood unit returned')
            ->body($unit->status === BloodUnitStatus::ToDiscard
                ? 'Recorded for discard, because it was past its expiration.'
                : 'Back in this facility\'s stock.')
            ->send();

        $this->redirect(BloodUnitResource::getUrl('view', ['record' => $unit->getKey()]));
    }

    public function submit(): void
    {
        $data = BloodUnitSchema::splitBloodType($this->form->getState());

        // The number found at the identify step; it is not part of this form.
        $data['external_serial_number'] = $this->outsideSerial;
        $data['external_din'] = $this->din;
        $data['external_product_code'] = $this->productCode;

        // A ValidationException from the action (a refused attestation, a
        // duplicate external code, a bad field) propagates untouched, so
        // Filament highlights the offending field in place.
        $unit = app(AddUnitFromOutsideAction::class)->handle($data, self::actor());

        Notification::make()
            ->success()
            ->title('Blood unit added')
            ->body($unit->status === BloodUnitStatus::ToDiscard
                ? 'Recorded for discard, because it was already past its expiration.'
                : 'Stored and fully screened on record.')
            ->send();

        $this->redirect(BloodUnitResource::getUrl('view', ['record' => $unit->getKey()]));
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
