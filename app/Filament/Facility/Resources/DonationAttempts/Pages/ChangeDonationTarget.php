<?php

namespace App\Filament\Facility\Resources\DonationAttempts\Pages;

use App\Actions\ChangeDonationTargetAction;
use App\Enums\BloodUnitStatus;
use App\Enums\DonationAction;
use App\Filament\Concerns\BuildsDonationTargetSteps;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Models\DonationAttempt;
use App\Services\BloodRequests\PaperRequestReference;
use App\Services\Donations\DonationTargetService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * R4.1, R5.2: change where a donation in progress goes, one step at a time.
 *
 * Opened from the attempt's page. It asks for the new target as the Record donation attempt wizard does (the same
 * steps), marks the target the donation has now, and ends on the reason and a review of the change. A target can be
 * chosen again with other details (another facility, another request, another way of keeping the blood); the same
 * target is not a change. The change is recorded when it is made, with no stated time.
 *
 * @property-read Schema $form
 */
class ChangeDonationTarget extends Page
{
    use BuildsDonationTargetSteps;
    use HasGroupedBreadcrumbs, InteractsWithRecord {
        // The trail names the record by its own crumb (recordBreadcrumb), not by Filament's.
        HasGroupedBreadcrumbs::getBreadcrumbs insteadof InteractsWithRecord;
    }

    protected static string $resource = DonationAttemptResource::class;

    protected string $view = 'filament.donations.record';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Change target';

    /**
     * @var array<string, mixed> | null
     */
    public ?array $data = [];

    /** The attempt's version when the page opened: the change is refused if someone else moved the attempt since. */
    public int $seenVersion = 0;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $attempt = $this->getRecord();

        abort_unless(Filament::auth()->user()?->can('recordStage', $attempt) ?? false, 403);

        if (! $attempt->status->isOpen()) {
            Notification::make()->warning()
                ->title('This donation has ended')
                ->body('Its target can only be changed while it is in progress.')
                ->send();

            $this->redirect(DonationAttemptResource::getUrl('view', ['record' => $attempt]));

            return;
        }

        $this->seenVersion = (int) $attempt->version;

        $this->form->fill([
            ...$this->targetDefaults(),
            // What the steps start on: the facility and the way of keeping the blood the donation has now.
            ...($attempt->walkin_intended_bsf_id === null ? [] : [
                'walkin_intended_bsf_id' => $attempt->walkin_intended_bsf_id,
                'walkin_collection_path' => $attempt->walkin_collection_path ?? BloodUnitStatus::Processing->value,
                'walkin_blood_group' => $attempt->walkin_blood_type === null
                    ? 'ANY'
                    : $attempt->walkin_blood_type.($attempt->walkin_rh_factor === 'POSITIVE' ? '+' : '-'),
            ]),
        ]);
    }

    /** The donation's page, between the list and this one. */
    protected function recordBreadcrumb(): ?array
    {
        return [DonationAttemptResource::getUrl('view', ['record' => $this->getRecord()]) => DonationAttemptResource::breadcrumbRecordTitle($this->getRecord())];
    }

    protected function knownBloodType(): ?array
    {
        return app(DonationTargetService::class)->knownBloodType($this->getRecord());
    }

    /** R4.1, B93: when the request no longer fits the donation (the donor's type, or nothing left waiting), say so before anything is chosen. */
    protected function targetNotice(): ?string
    {
        $reason = app(DonationTargetService::class)->blockedReason($this->getRecord());

        if ($reason === null) {
            return null;
        }

        return $reason.' No stage can be recorded toward it. Make it a walk-in, or point it at a request that can take this blood.';
    }

    protected function currentRequestId(): ?string
    {
        return $this->getRecord()->request_id;
    }

    /**
     * The target the donation has now is marked. A card with nothing to vary (this blood bank's inventory) cannot be
     * chosen again; the others can, with other details.
     */
    protected function targetCardMarks(): array
    {
        $attempt = $this->getRecord();

        return match (true) {
            $attempt->request_id !== null && $attempt->request?->from_unverified_bsf_id !== null => ['unverified_request' => ['note' => 'Current']],
            $attempt->request_id !== null => ['request' => ['note' => 'Current']],
            $attempt->walkin_intended_bsf_id !== null => ['other_facility' => ['note' => 'Current']],
            default => ['inventory' => ['note' => 'Current', 'disabled' => true]],
        };
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    Wizard::make([
                        $this->targetStep(),
                        $this->requestStep(),
                        $this->facilityStep(),
                        $this->paperRequestStep(),
                        $this->reasonStep(),
                        $this->reviewStep(),
                    ])
                        // Enter inside a field must not submit the whole form.
                        ->extraAlpineAttributes([
                            'x-on:keydown.enter' => 'if ($event.target.matches(\'input:not([type=checkbox]):not([type=radio])\')) { $event.preventDefault() }',
                        ])
                        ->nextAction(fn (Action $action): Action => $action->extraAttributes(['class' => 'wizard-next']))
                        ->submitAction(new HtmlString(Blade::render(<<<'BLADE'
                            <x-filament::button type="submit" size="sm">Change target</x-filament::button>
                            BLADE))),
                ])
                    ->livewireSubmitHandler('submit'),
            ])
            ->statePath('data');
    }

    private function reasonStep(): Step
    {
        return Step::make('Reason')
            ->description('Why it changes')
            ->schema([
                $this->heading('Reason', 'Why the donation is going somewhere else'),

                Textarea::make('details')
                    ->label('Reason for change')
                    ->rows(3)
                    ->required()
                    ->maxLength(2000)
                    ->validationMessages(['required' => 'Say why the target is changing.']),
            ]);
    }

    private function reviewStep(): Step
    {
        return Step::make('Review')
            ->description('Check the change')
            ->schema([
                $this->heading('Review', 'Check the change before it is made'),

                View::make('filament.forms.target-change-review')
                    ->viewData(fn (): array => $this->reviewData()),
            ]);
    }

    /**
     * @return array{from: string, to: string, details: array<string, string>, reason: string, warning: string|null}
     */
    private function reviewData(): array
    {
        $attempt = $this->getRecord();
        $targets = app(DonationTargetService::class);
        $viewer = Filament::getTenant()?->getKey();
        $paper = $attempt->request?->from_unverified_bsf_id !== null
            ? app(PaperRequestReference::class)->line($attempt->request, $viewer)
            : null;

        return [
            'from' => $targets->targetLabel($targets->describe($attempt), $viewer),
            'to' => $this->targetLine(),
            'details' => $this->targetDetails(),
            'reason' => trim((string) ($this->data['details'] ?? '')),
            // R5.2: the paper request belongs to this donation alone, so leaving it ends it.
            'warning' => $paper === null ? null : $paper.' belongs to this donation alone, so its slots are cancelled when the target changes.',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Back to the donation')
                ->link()
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(fn (): string => DonationAttemptResource::getUrl('view', ['record' => $this->getRecord()])),
        ];
    }

    public function submit(): void
    {
        $data = $this->form->getState();
        $attempt = $this->getRecord();
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        if ($staff === null) {
            throw new \LogicException('No BSF staff account is available for the current user.');
        }

        try {
            [$action, $payload] = $this->changeFrom($data, $attempt);

            app(ChangeDonationTargetAction::class)->handle(
                attempt: $attempt,
                action: $action,
                data: $payload,
                actor: $staff,
                baseVersion: $this->seenVersion,
            );
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $message = (string) collect($messages)->first();

                // Not about a field of the form: the donation moved, or ended, since the page opened.
                if (in_array($field, ['version', 'status'], true)) {
                    Notification::make()->danger()->title('Not changed')->body($message)->send();

                    return;
                }

                $this->addError('data.'.$field, $message);
            }

            return;
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title('Not changed')->body($exception->getMessage())->send();

            return;
        }

        Notification::make()->success()->title('Target changed')->send();

        $this->redirect(DonationAttemptResource::getUrl('view', ['record' => $attempt]));
    }

    /**
     * What the wizard chose, as the action takes it. A request is a change to one, or to another one; the rest are walk-ins.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: DonationAction, 1: array<string, mixed>}
     *
     * @throws ValidationException
     */
    private function changeFrom(array $data, DonationAttempt $attempt): array
    {
        $reason = (string) ($data['details'] ?? '');
        $toRequest = $attempt->request_id === null ? DonationAction::ChangeToRequested : DonationAction::RequestChanged;

        return match ($data['target'] ?? null) {
            'request' => [$toRequest, ['details' => $reason, 'request_id' => $data['request_id'] ?? null]],
            'unverified_request' => [$toRequest, [
                'details' => $reason,
                'paper_request' => app(DonationTargetService::class)->paperRequestFrom($data, $this->knownBloodType()),
            ]],
            'other_facility' => [DonationAction::ChangeToWalkIn, [
                'details' => $reason,
                'walkin_intended_bsf_id' => $data['walkin_intended_bsf_id'] ?? null,
                'walkin_collection_path' => $data['walkin_collection_path'] ?? null,
                'walkin_blood_group' => $data['walkin_blood_group'] ?? null,
            ]],
            default => [DonationAction::ChangeToWalkIn, ['details' => $reason]],
        };
    }
}
