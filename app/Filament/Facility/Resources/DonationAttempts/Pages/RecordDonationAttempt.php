<?php

namespace App\Filament\Facility\Resources\DonationAttempts\Pages;

use App\Actions\DonorContactIntake;
use App\Actions\RecordDonationAttemptAction;
use App\Actions\SearchProfilesForDonationAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\ContactKind;
use App\Enums\ProfileBlockStatus;
use App\Filament\Concerns\BuildsDonationTargetSteps;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\KeepsFormDraft;
use App\Filament\Facility\Pages\RegisterAccount;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Filament\Forms\DateTimeFields;
use App\Filament\Forms\OptionCards;
use App\Filament\Forms\ProfileDetails;
use App\Models\BloodDrive;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\DonorClaimedContact;
use App\Models\Profile;
use App\Services\BloodRequests\OpenRequestFinder;
use App\Support\ActorRole;
use App\Support\AddressLabel;
use App\Support\BarangayReference;
use App\Support\ContactNormalizer;
use App\Support\DonationIntakeSteps;
use App\Support\DonorAge;
use App\Support\NameSuffix;
use App\Support\ProfilePickerOption;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * R4.1, R1.1, R4.5: record a donation attempt for whoever is at the desk.
 *
 * A wizard whose steps a person does not need are not shown (DonationIntakeSteps): where the
 * attempt came from (this blood bank, or a blood drive and which one), the person, their
 * contact (new people, and users left with none), a photo (anyone without one), the target,
 * and when it began (now, or a time staff state).
 * Nothing is created until the last step; then the person, the donor record,
 * their contacts and the attempt are made together (RecordDonationAttemptAction)
 * and staff are returned to the Donations list to see it.
 *
 * R8.4 (drafted, B183): each Next keeps the source, the drive, an existing person picked and the target's choices (KeepsFormDraft).
 * What is typed about a new person, their contacts and photo, the physician and patient of a paper request, the start time and
 * the consents are never kept. Opened for a request or a donor (`?request=`, `?donor=`) the form starts from that, not the draft.
 *
 * @property-read Schema $form
 */
class RecordDonationAttempt extends Page
{
    use BuildsDonationTargetSteps;
    use HasGroupedBreadcrumbs;
    use KeepsFormDraft;

    protected static string $resource = DonationAttemptResource::class;

    protected string $view = 'filament.donations.record';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Record donation attempt';

    /**
     * @var array<string, mixed> | null
     */
    public ?array $data = [];

    /** The request the page was opened for (`?request=`, from the request's page), kept chosen on the Request step. */
    public ?string $preselectedRequest = null;

    public function mount(): void
    {
        abort_unless(DonationAttemptResource::canCreate(), 403);

        $this->preselectedRequest = $this->requestedRequestId();

        $defaults = [
            ...ProfileDetails::defaults(),
            'source' => 'facility',
            'start_mode' => 'now',
            ...$this->targetDefaults(),
            ...($this->preselectedRequest === null ? [] : ['target' => 'request', 'request_id' => $this->preselectedRequest]),
            'profile_id' => $this->requestedProfileId(),
        ];

        // Opened for a request or a donor, the form starts from that; otherwise from the draft, where there is one.
        if (filled(request()->query('request')) || filled(request()->query('donor'))) {
            $this->form->fill($defaults);

            return;
        }

        $this->restoreDraft($defaults);
    }

    protected function draftForm(): string
    {
        return 'record-donation-attempt';
    }

    /** @return list<string> */
    protected function draftFields(): array
    {
        return ['source', 'from_blood_drive_id', 'profile_id', 'target', 'request_id', 'walkin_intended_bsf_id', 'walkin_collection_path', 'walkin_blood_group', 'paper_facility_id', 'paper_blood_group', 'paper_components'];
    }

    /** A person who can no longer be picked, a drive that cannot be linked now and a request that is no longer open are left out. */
    protected function cleanDraft(): ?string
    {
        $left = [];

        if (filled($this->data['profile_id'] ?? null) && $this->whyNotPickable((int) $this->data['profile_id']) !== null) {
            $this->data['profile_id'] = null;
            $left[] = 'the person';
        }

        if (filled($this->data['from_blood_drive_id'] ?? null) && ! ($this->linkableQuery()?->whereKey((int) $this->data['from_blood_drive_id'])->exists() ?? false)) {
            $this->data['from_blood_drive_id'] = null;
            $left[] = 'the blood drive';
        }

        $staff = Filament::auth()->user()?->bsfStaffAccount;

        if (filled($this->data['request_id'] ?? null) && ($staff === null || app(OpenRequestFinder::class)->find($staff, (string) $this->data['request_id'], null, null, null) === null)) {
            $this->data['request_id'] = null;
            $left[] = 'the blood request';
        }

        return $left === [] ? null : 'Left out because it is no longer available: '.implode(', ', $left).'.';
    }

    protected function keepsRequestChoice(): bool
    {
        return $this->preselectedRequest !== null;
    }

    /**
     * A request's page opens this wizard with `?request=<id>`, so the donation's target is already that request. Only a request
     * that could be picked there (open, waiting for a unit, one this facility may read) is carried over; any other leaves the
     * target as it starts, with the reason said.
     */
    private function requestedRequestId(): ?string
    {
        $id = request()->query('request');
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        if (! is_string($id) || $id === '' || $staff === null) {
            return null;
        }

        if (app(OpenRequestFinder::class)->find($staff, $id, null, null, null) === null) {
            Notification::make()->warning()->title('Not started for this request')->body('It is not waiting for a donation any more.')->send();

            return null;
        }

        return $id;
    }

    /**
     * The donor's page opens this wizard with `?donor=<id>`, so the Person step already has them.
     * Only someone who could be picked there is carried over; anyone else (not found, deferred,
     * inside the donation interval, donating) leaves the step empty, with the reason said.
     */
    private function requestedProfileId(): ?int
    {
        $donorId = request()->query('donor');

        if (! is_numeric($donorId)) {
            return null;
        }

        $profileId = Donor::query()->whereKey((int) $donorId)->value('profile_id');

        if ($profileId === null) {
            return null;
        }

        $reason = $this->whyNotPickable((int) $profileId);

        if ($reason !== null) {
            Notification::make()->warning()->title('Not started for this donor')->body($reason)->send();

            return null;
        }

        return (int) $profileId;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    Wizard::make([
                        $this->savingDraft($this->sourceStep()),
                        $this->savingDraft($this->driveStep()),
                        $this->personStep(),
                        $this->contactStep(),
                        $this->photoStep(),
                        $this->savingDraft($this->targetStep()),
                        $this->savingDraft($this->requestStep()),
                        $this->savingDraft($this->facilityStep()),
                        $this->savingDraft($this->paperRequestStep()),
                        $this->startStep(),
                        $this->reviewStep(),
                    ])
                        // Enter inside a field must not submit the whole form.
                        ->extraAlpineAttributes([
                            'x-on:keydown.enter' => 'if ($event.target.matches(\'input:not([type=checkbox]):not([type=radio])\')) { $event.preventDefault() }',
                        ])
                        // Held while an address list is loading (set by address-cascade.js).
                        ->nextAction(fn (Action $action): Action => $action
                            ->extraAttributes(['wire:loading.attr' => 'disabled', 'x-bind:disabled' => '$store.location?.loading', 'class' => 'wizard-next']))
                        ->submitAction(new HtmlString(Blade::render(<<<'BLADE'
                            <x-filament::button type="submit" size="sm">Start donation attempt</x-filament::button>
                            BLADE))),
                ])
                    ->livewireSubmitHandler('submit'),
            ])
            ->statePath('data')
            ->record(new Profile);
    }

    private function sourceStep(): Step
    {
        return Step::make('Source')
            ->description('Where the donation attempt came from')
            ->schema([
                $this->heading('Source', 'Where the donation attempt came from'),

                // Not live: the choice stays in the browser, and Next decides whether the
                // drive step follows.
                OptionCards::make('source')
                    ->label('The donation attempt came from')
                    ->cards([
                        'facility' => [
                            'label' => 'This blood bank',
                            'description' => 'A walk-in at this facility',
                            'icon' => 'heroicon-o-building-office-2',
                        ],
                        'drive' => [
                            'label' => 'A blood drive',
                            'description' => 'Collected at a drive this facility hosts or joined',
                            'icon' => 'heroicon-o-megaphone',
                        ],
                    ])
                    ->centered()
                    ->default('facility')
                    ->required(),
            ]);
    }

    /**
     * Drafted R5.3: only a drive that has started and was not cancelled can be linked, and
     * only one this facility hosted or accepted a partnership for. The same scope the guard
     * enforces (`BloodDrive::linkableBy()`), so the list cannot offer what would be refused.
     *
     * Cards with a search box and an age filter, all in the browser: there can be many drives,
     * and staff reach for the ongoing one or one from the last few days.
     */
    private function driveStep(): Step
    {
        return Step::make('Blood drive')
            ->description('The drive it came from')
            ->visible(fn (): bool => ($this->data['source'] ?? null) === 'drive')
            ->schema([
                $this->heading('Blood drive', 'The drive it came from'),

                ViewField::make('from_blood_drive_id')
                    ->label('Blood drive')
                    ->view('filament.forms.drive-picker')
                    ->viewData(fn (): array => $this->driveList(''))
                    ->required(fn (): bool => ($this->data['source'] ?? null) === 'drive')
                    ->validationMessages(['required' => 'Choose a blood drive, or go back and choose "This blood bank".']),
            ]);
    }

    /**
     * Staff say when the attempt began, because they may be recording it afterwards. Never in
     * the future and never before the donor could have donated; the drive's hours are only a
     * warning, said in the browser as the choice is made.
     */
    private function startStep(): Step
    {
        return Step::make('Start')
            ->description('When the donation attempt began')
            ->schema([
                $this->heading('Donation start timestamp', 'When the donation attempt began'),

                Radio::make('start_mode')
                    ->label('The donation attempt')
                    ->options([
                        'now' => 'will begin now',
                        'earlier' => 'already began',
                    ])
                    ->default('now')
                    ->required(),

                // A typed date and time, the time held to what the date allows, in the browser.
                // The earliest is the donor's first day they could donate (R6.3); the latest is now.
                DateTimeFields::make('started_at')
                    ->label('It began at')
                    ->earliest(fn (): ?Carbon => $this->earliestStart())
                    ->latestIsNow()
                    ->help(fn (): ?string => $this->earliestStartNote())
                    ->required(fn (): bool => ($this->data['start_mode'] ?? 'now') === 'earlier')
                    ->validationMessages(['required' => 'Give the time the donation attempt began.'])
                    // Shown and hidden in the browser, with no request, taking no row while hidden;
                    // the server still requires it only when "already began" is chosen.
                    ->visibleJs("\$get('start_mode') === 'earlier'"),
                View::make('filament.forms.attempt-window-warning')
                    ->viewData(fn (): array => ['windows' => $this->driveWindows()]),
            ]);
    }

    private function personStep(): Step
    {
        return Step::make('Person')
            ->description('Find the person, or add them')
            // A person picked means the new-person form is not used: what was typed there is
            // dropped before it can be validated (the form is only hidden in the browser).
            ->beforeValidation(fn () => $this->forgetTypedDetailsWhenPicked())
            // Typed details that match someone on file are refused, not carried over. Then, for the
            // Contact step that may follow, each contact the person's record claims starts on "Still correct".
            ->afterValidation(function (): void {
                $this->refuseTypedMatch();
                $this->forgetRequestThatNoLongerFits();
                $this->startContactAnswersOnKeep();
                $this->saveDraft();
            })
            ->schema([
                $this->heading('Person', 'Find the person, or add them'),

                Select::make('profile_id')
                    ->label('Existing person')
                    ->placeholder('Search by name, or scan a donor code…')
                    ->helperText('Leave empty to add a new person.')
                    ->searchable()
                    // Each result is a row with the person's picture, so they can be told apart.
                    ->allowHtml()
                    // Not live: picking or clearing a person only changes what the browser shows
                    // (the new-person form below). The steps a person does not need drop out when
                    // Next is pressed, which is when the server sees the choice anyway.
                    ->getSearchResultsUsing(fn (string $search): array => $this->searchOptions($search))
                    ->getOptionLabelUsing(fn (int|string $value): string => ($profile = Profile::query()->find($value)) !== null
                        ? ProfilePickerOption::html($profile, compact: true)
                        : '')
                    ->disableOptionWhen(fn (int|string $value): bool => $this->whyNotPickable((int) $value) !== null)
                    ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                        if (filled($value) && ($reason = $this->whyNotPickable((int) $value)) !== null) {
                            $fail($reason);
                        }
                    }),

                Section::make('New person')
                    ->description('Fill in the identity details of the person.')
                    ->columns(2)
                    // Hidden and shown in the browser the moment a person is picked or cleared.
                    // Not disabled for the server: that is decided when the page last rendered,
                    // so clearing the person would show fields that still refuse typing. What was
                    // typed while a person is picked is dropped before validation instead
                    // (forgetTypedDetailsWhenPicked()).
                    ->extraAttributes(['x-show' => "! \$wire.\$get('data.profile_id')"])
                    ->schema(ProfileDetails::fields(
                        required: fn (Get $get): bool => blank($get('profile_id')),
                        seed: fn (): array => $this->seededProvinces(),
                        donating: true,
                    )),
            ]);
    }

    private function contactStep(): Step
    {
        return Step::make('Contact')
            ->description('How to reach them')
            ->visible(fn (): bool => DonationIntakeSteps::contactNeeded($this->currentProfile()))
            ->beforeValidation(fn () => $this->forgetContactsOfKindsKept())
            // The same checks the attempt will make, so a refused contact is shown here.
            ->afterValidation(function (): void {
                try {
                    $intake = app(DonorContactIntake::class);
                    $profile = $this->currentProfile();

                    $intake->assertReachable($profile, $intake->parse($this->data, $profile), $this->contactAnswers());
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(
                        collect($exception->errors())->mapWithKeys(fn (array $messages, string $field): array => ['data.'.$field => $messages])->all(),
                    );
                }

                $this->saveDraft();
            })
            ->schema([
                $this->heading('Contact', 'How to reach them'),

                Placeholder::make('contact_note')
                    ->hiddenLabel()
                    ->content(fn (): string => $this->claimsOnFile()->isEmpty()
                        ? 'One of these is required. Neither is verified here; the person confirms ownership if they register an account.'
                        : 'Ask the donor whether each contact on file is still correct, and remove any that is not. A donor has at most one email and one phone number, so to change one, remove it and give the new one. Nothing is verified here.'),

                // One answer for each contact the donor record claims (R2.5); the answers stay in the
                // browser until the attempt is created.
                Group::make(fn (): array => $this->claimsOnFile()
                    ->map(fn (DonorClaimedContact $claim): Radio => Radio::make((string) $claim->contact_id)
                        ->label(($claim->contact->kind->getLabel()).': '.(ContactNormalizer::parse($claim->contact->contact)['display'] ?? $claim->contact->contact))
                        ->options(['keep' => 'Still correct', 'remove' => 'Remove'])
                        ->inline()
                        ->required()
                        ->validationMessages(['required' => 'Say whether this contact is still correct or should be removed.']))
                    ->all())
                    ->statePath('contact_answers')
                    ->visible(fn (): bool => $this->claimsOnFile()->isNotEmpty()),

                $this->contactInput('phone', 'Phone number', ContactKind::PhoneNumber, 'email')
                    ->tel()
                    ->placeholder('09XX XXX XXXX'),
                $this->contactInput('email', 'Email', ContactKind::Email, 'phone')
                    ->email(),
            ]);
    }

    /**
     * A phone or email to give. Where the donor record already claims one of this kind it is offered
     * only once that one is removed, which the browser decides from the answers; and one of the two is
     * required only when no contact is on file (otherwise the answers decide, in assertReachable()).
     */
    private function contactInput(string $name, string $label, ContactKind $kind, string $other): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->required(fn (Get $get): bool => $this->claimsOnFile()->isEmpty() && blank($get($other)))
            ->validationMessages(['required' => 'Give a phone number or an email address.'])
            ->visibleJs(function () use ($kind): string {
                $held = $this->claimsOnFile()->filter(fn (DonorClaimedContact $claim): bool => $claim->contact->kind === $kind)->pluck('contact_id');

                return $held->isEmpty() ? 'true' : $held->map(fn (int $id): string => "\$get('contact_answers.{$id}') === 'remove'")->implode(' && ');
            });
    }

    private function photoStep(): Step
    {
        return Step::make('Photo')
            ->description('So staff can tell them apart')
            ->visible(fn (): bool => DonationIntakeSteps::photoNeeded($this->currentProfile()))
            ->schema([
                $this->heading('Photo', 'So staff can tell them apart'),

                FileUpload::make('photo')
                    ->label('Photo of the person')
                    ->image()
                    ->disk('public')
                    ->directory('profiles')
                    ->visibility('public')
                    ->maxSize(5120)
                    // Required in production; skippable while developing and testing.
                    ->required(fn (): bool => DonationIntakeSteps::photoRequired()),
            ]);
    }

    /** The donor's own blood type, once it is on their record. */
    protected function knownBloodType(): ?array
    {
        $donor = $this->currentDonor();

        return $donor?->blood_type !== null && $donor?->rh_factor !== null ? [$donor->blood_type, $donor->rh_factor] : null;
    }

    private function currentDonor(): ?Donor
    {
        $profile = $this->currentProfile();

        return $profile === null ? null : Donor::query()->where('profile_id', $profile->getKey())->first();
    }

    /**
     * The one place everything is stated before anything is created, with the
     * confirmation that goes with a blocked person next to what it authorises.
     */
    private function reviewStep(): Step
    {
        return Step::make('Review')
            ->description('Check everything before it is created')
            ->schema([
                $this->heading('Review', 'Check everything before it is created'),

                View::make('filament.forms.donation-review')
                    ->viewData(fn (Get $get): array => $this->reviewData($get)),

                // Taking part is the person's consent, so it unblocks their profile.
                Checkbox::make('unblock_blocked')
                    ->label('This person is here to donate. Starting the attempt unblocks their profile.')
                    ->visible(fn (): bool => $this->profileIsBlocked())
                    ->accepted(fn (): bool => $this->profileIsBlocked())
                    ->validationMessages(['accepted' => RecordDonationAttemptAction::blockedMessage()]),

                // R4.1: for a donor of 16 or 17 on the day of the attempt, a parent's consent is required. Shown from the
                // server, not the browser: the age of a person picked from the list is only known here.
                Checkbox::make('parental_consent')
                    ->label('A parent has consented')
                    ->visible(fn (): bool => $this->parentalConsentApplies())
                    ->accepted(fn (): bool => $this->parentalConsentApplies())
                    ->validationMessages(['accepted' => StartDonationAttemptAction::parentalConsentMessage()]),
            ]);
    }

    /** Whether the person is under 18 on the day the attempt began, so a parent's consent is recorded. */
    private function parentalConsentApplies(): bool
    {
        $birthdate = $this->currentProfile()?->birthdate ?? ($this->data['birthdate'] ?? null);

        return filled($birthdate) && DonorAge::needsParentalConsent($birthdate, $this->statedStart() ?? now());
    }

    /** What the picker shows before anyone searches: this many drives, ongoing ones first. */
    private const DRIVE_LIST_DEFAULT = 5;

    /** What a search returns at most, so a vague word cannot send the whole history. */
    private const DRIVE_SEARCH_LIMIT = 10;

    /**
     * The drives this facility may link to (`BloodDrive::linkableBy()`, the guard's own rule),
     * ongoing first and then finished, newest first.
     *
     * @return Builder<BloodDrive>|null
     */
    private function linkableQuery(): ?Builder
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof BsfVerified) {
            return null;
        }

        return BloodDrive::query()
            ->linkableBy($tenant)
            ->with('headedBy')
            ->orderByRaw('(`blood_drives`.`end` > ?) desc', [now()])
            ->orderByDesc('blood_drives.end');
    }

    /**
     * The picker's list. Without a search: every drive running now, filled up to
     * DRIVE_LIST_DEFAULT with the most recent finished ones. With one: whatever matches the
     * venue, its address, the host's display or full name, or the drive's date, at most
     * DRIVE_SEARCH_LIMIT, with how many matched in all. Searching is the only way to older
     * drives, and it has no age limit.
     *
     * Called by the browser as someone types (debounced). It reads only, and only within the
     * drives this facility may link to, so it cannot surface what the guard would refuse.
     *
     * @return array{drives: list<array<string, mixed>>, total: int}
     */
    public function searchDrives(string $query = ''): array
    {
        return $this->driveList($query);
    }

    /**
     * @return array{drives: list<array<string, mixed>>, total: int}
     */
    private function driveList(string $search): array
    {
        $base = $this->linkableQuery();

        if ($base === null) {
            return ['drives' => [], 'total' => 0];
        }

        $needle = trim(mb_substr($search, 0, 100));

        if ($needle === '') {
            $ongoing = (clone $base)->where('blood_drives.end', '>', now())->get();
            $fill = max(0, self::DRIVE_LIST_DEFAULT - $ongoing->count());
            $finished = $fill === 0
                ? collect()
                : (clone $base)->where('blood_drives.end', '<=', now())->limit($fill)->get();

            $drives = $ongoing->concat($finished)->values();

            return ['drives' => $this->driveCards($drives), 'total' => $drives->count()];
        }

        // "%" and "_" in what was typed are text, not wildcards.
        $like = '%'.addcslashes($needle, '\\%_').'%';

        $matching = $base->where(function (Builder $query) use ($like): void {
            $query->where('blood_drives.venue_name', 'like', $like)
                ->orWhere('blood_drives.complete_address', 'like', $like)
                ->orWhereRaw("DATE_FORMAT(`blood_drives`.`start`, '%b %e, %Y') like ?", [$like])
                ->orWhereRaw("DATE_FORMAT(`blood_drives`.`end`, '%b %e, %Y') like ?", [$like])
                ->orWhereHas('headedBy', fn (Builder $host): Builder => $host
                    ->where('display_name', 'like', $like)
                    ->orWhereHas('bsf', fn (Builder $bsf): Builder => $bsf->where('full_name', 'like', $like)));
        });

        $total = (clone $matching)->count();

        return [
            'drives' => $this->driveCards($matching->limit(self::DRIVE_SEARCH_LIMIT)->get()),
            'total' => $total,
        ];
    }

    /**
     * What the picker draws, one card per drive, and what the start warning reads.
     *
     * @param  Collection<int, BloodDrive>  $drives
     * @return list<array{id: int, venue: string, host: string, hours: string, ongoing: bool, start: string, end: string}>
     */
    private function driveCards(Collection $drives): array
    {
        return $drives
            ->map(fn (BloodDrive $drive): array => [
                'id' => $drive->getKey(),
                'venue' => $drive->venue_name,
                'host' => $drive->headedBy?->display_name ?? 'an unknown facility',
                'hours' => $this->driveHours($drive),
                'ongoing' => ! $drive->isFinished(),
                'start' => $drive->start->format('Y-m-d H:i'),
                'end' => $drive->end->format('Y-m-d H:i'),
            ])
            ->values()
            ->all();
    }

    private function driveHours(BloodDrive $drive): string
    {
        $sameDay = $drive->start->isSameDay($drive->end);

        return $sameDay
            ? $drive->start->format('M j, Y g:i A').' to '.$drive->end->format('g:i A')
            : $drive->start->format('M j, Y g:i A').' to '.$drive->end->format('M j, Y g:i A');
    }

    /**
     * What the browser needs to warn that a time is outside a drive's hours: the window of
     * each drive on the default list and of the one chosen, which may have come from a search.
     * A drive chosen from a later search is added in the browser as it is picked.
     *
     * @return array<int, array{start: string, end: string, label: string}>
     */
    private function driveWindows(): array
    {
        $cards = $this->driveList('')['drives'];

        if (($chosen = $this->selectedDrive()) !== null) {
            $cards = array_merge($cards, $this->driveCards(collect([$chosen])));
        }

        return collect($cards)
            ->mapWithKeys(fn (array $card): array => [$card['id'] => [
                'start' => $card['start'],
                'end' => $card['end'],
                'label' => $card['hours'],
            ]])
            ->all();
    }

    private function selectedDrive(): ?BloodDrive
    {
        if (($this->data['source'] ?? null) !== 'drive' || blank($this->data['from_blood_drive_id'] ?? null)) {
            return null;
        }

        return $this->linkableQuery()?->whereKey((int) $this->data['from_blood_drive_id'])->first();
    }

    /**
     * The first moment the person could have donated (R6.3), or null when nothing bounds it:
     * a first-time donor, or someone not yet on file. The one definition, from the helper.
     */
    private function earliestStart(): ?Carbon
    {
        $profile = $this->currentProfile();

        if ($profile === null) {
            return null;
        }

        $donor = Donor::query()->where('profile_id', $profile->getKey())->first();
        $earliest = $donor?->standing()->earliestEligibleOn();

        return $earliest !== null ? Carbon::instance($earliest->startOfDay()) : null;
    }

    private function earliestStartNote(): ?string
    {
        $earliest = $this->earliestStart();

        return $earliest === null
            ? null
            : 'Earliest: '.$earliest->format('M j, Y').', the first day this person could donate.';
    }

    /**
     * @return array<int|string, string>
     */
    private function searchOptions(string $search): array
    {
        return app(SearchProfilesForDonationAction::class)->handle($search)
            ->mapWithKeys(fn ($match): array => [
                $match->profile->getKey() => ProfilePickerOption::html($match->profile, note: $match->blocker?->label()),
            ])
            ->all();
    }

    /** Why a person cannot be picked, or null when they can. */
    private function whyNotPickable(int $profileId): ?string
    {
        $profile = Profile::query()->find($profileId);

        if ($profile === null) {
            return 'The selected person no longer exists.';
        }

        return app(SearchProfilesForDonationAction::class)->matchProfile($profile)->blocker?->message();
    }

    /**
     * The new-person form is hidden in the browser, not removed, so typed details can be left
     * in it when a person is then picked. They are put back to the blank form, so a refused
     * suffix or birthdate nobody can see never blocks the attempt, and nothing typed is kept.
     */
    private function forgetTypedDetailsWhenPicked(): void
    {
        if (blank($this->data['profile_id'] ?? null)) {
            return;
        }

        $this->data = [
            ...$this->data,
            'last_name' => null,
            'first_name' => null,
            'middle_name' => null,
            'suffix' => null,
            ...ProfileDetails::defaults(),
        ];
    }

    /**
     * B185: the request is chosen after the person and depends on the donor's blood type, so a different person takes back a
     * request that is not for their type; the Request step then asks again.
     */
    private function forgetRequestThatNoLongerFits(): void
    {
        if (filled($this->data['request_id'] ?? null) && ! $this->requestIsOffered($this->data['request_id'])) {
            $this->data['request_id'] = null;
        }
    }

    /** The person chosen or carried over, if there is one yet. */
    private function currentProfile(): ?Profile
    {
        $id = $this->data['profile_id'] ?? null;

        return filled($id) ? Profile::query()->find($id) : null;
    }

    /** The contacts the donor record claims, for a person with no account (R2.5). */
    private function claimsOnFile(): Collection
    {
        return DonationIntakeSteps::claimsToReconfirm($this->currentProfile());
    }

    /**
     * What staff answered for each contact on file, `keep` or `remove`, by contact id.
     *
     * @return array<int|string, mixed>
     */
    private function contactAnswers(): array
    {
        return is_array($this->data['contact_answers'] ?? null) ? $this->data['contact_answers'] : [];
    }

    /**
     * R2.5: each contact on file starts as "Still correct", the answer staff give most often, so the Contact step
     * opens with it selected (the radios are built once the person is known, after the fill has run, so they have
     * no default of their own). An answer already given stays; answers left from a person chosen before are dropped.
     */
    private function startContactAnswersOnKeep(): void
    {
        $given = $this->contactAnswers();

        $this->data['contact_answers'] = $this->claimsOnFile()
            ->mapWithKeys(fn (DonorClaimedContact $claim): array => [$claim->contact_id => $given[$claim->contact_id] ?? 'keep'])
            ->all();
    }

    /**
     * A phone or email typed for a kind the donor still holds is not offered (the browser hides it),
     * so it is dropped before it can be checked or kept, as the new-person form is when a person is picked.
     */
    private function forgetContactsOfKindsKept(): void
    {
        $answers = $this->contactAnswers();

        foreach ([ContactKind::PhoneNumber->value => 'phone', ContactKind::Email->value => 'email'] as $kind => $field) {
            $stays = $this->claimsOnFile()->contains(fn (DonorClaimedContact $claim): bool => $claim->contact->kind->value === $kind
                && ($answers[$claim->contact_id] ?? null) !== 'remove');

            if ($stays) {
                $this->data[$field] = null;
            }
        }
    }

    private function profileIsBlocked(): bool
    {
        return $this->currentProfile()?->block_status === ProfileBlockStatus::Blocked;
    }

    /**
     * After the person step validates: typed details that match someone on file are
     * refused, and staff pick that person from the search. Nothing is carried over or
     * changed, so what staff typed is never silently turned into another person.
     */
    private function refuseTypedMatch(): void
    {
        if (filled($this->data['profile_id'] ?? null)) {
            return;
        }

        $match = app(SearchProfilesForDonationAction::class)->matchIdentity(
            (string) ($this->data['last_name'] ?? ''),
            (string) ($this->data['first_name'] ?? ''),
            (string) ($this->data['middle_name'] ?? ''),
            (string) ($this->data['suffix'] ?? ''),
            (string) ($this->data['sex'] ?? ''),
            is_string($this->data['birthdate'] ?? null) ? $this->data['birthdate'] : null,
        );

        if ($match !== null) {
            throw ValidationException::withMessages([
                'data.birthdate' => RecordDonationAttemptAction::alreadyOnFileMessage($match->profile->full_name),
            ]);
        }
    }

    /**
     * What the Review step shows, laid out as the create-user review is: the person's
     * picture and name broken down, how they can be reached, and where the donation goes.
     *
     * @return array{person: array<string, string>, existing: bool, avatar: string, contacts: list<string>, target: string, targetDetails: array<string, string>, source: string, started: string, startedNote: string|null}
     */
    private function reviewData(Get $get): array
    {
        $profile = $this->currentProfile();

        if ($profile !== null) {
            [$last, $first, $middle, $suffix] = [$profile->last_name, $profile->first_name, $profile->middle_name, $profile->suffix];
            $sex = $profile->sex instanceof \BackedEnum ? $profile->sex->value : (string) $profile->sex;
            $birthdate = $profile->birthdate;
            $address = AddressLabel::forBarangay($profile->barangay_id);
            $avatar = $profile->avatar_url;
        } else {
            [$last, $first, $middle, $suffix] = [$get('last_name'), $get('first_name'), $get('middle_name'), $get('suffix')];
            $sex = (string) $get('sex');
            $birthdate = $get('birthdate');
            $address = $this->typedAddressLabel();
            $avatar = $this->uploadedPhotoUrl($get('photo')) ?? Profile::defaultAvatarUrl();
        }

        return [
            'person' => [
                'Last name' => filled($last) ? trim((string) $last) : '—',
                'First name' => filled($first) ? trim((string) $first) : '—',
                'Middle name' => filled($middle) ? trim((string) $middle) : '—',
                'Suffix' => filled($suffix) ? (NameSuffix::parse((string) $suffix) ?? trim((string) $suffix)) : '—',
                'Sex' => ucfirst(strtolower($sex)),
                'Birthdate' => filled($birthdate) ? Carbon::parse($birthdate)->format('M j, Y') : '—',
                'Address' => $address !== '' ? $address : '—',
            ],
            'existing' => $profile !== null,
            'avatar' => $avatar,
            'contacts' => $this->contactLines($get),
            'target' => $this->targetLine(),
            'targetDetails' => $this->targetDetails(),
            'source' => $this->sourceLine(),
            'started' => $this->startedLine(),
            'startedNote' => $this->startedNote(),
        ];
    }

    private function sourceLine(): string
    {
        $drive = $this->selectedDrive();

        return $drive === null
            ? 'This blood bank'
            : 'Blood drive: '.$drive->venue_name.' ('.$this->driveHours($drive).')';
    }

    /** When it began, with how long ago that is so staff see what they are attesting. */
    private function startedLine(): string
    {
        $at = $this->statedStart();

        if ($at === null) {
            return 'Now';
        }

        return $at->format('M j, Y g:i A').' ('.$at->diffForHumans().')';
    }

    private function startedNote(): ?string
    {
        $drive = $this->selectedDrive();
        $at = $this->statedStart() ?? now();

        return $drive !== null && ! $drive->containsTime($at)
            ? 'This time is outside the drive\'s hours. It will be recorded as such.'
            : null;
    }

    private function statedStart(): ?Carbon
    {
        if (($this->data['start_mode'] ?? 'now') !== 'earlier' || blank($this->data['started_at'] ?? null)) {
            return null;
        }

        try {
            return Carbon::parse((string) $this->data['started_at']);
        } catch (\Throwable) {
            return null;
        }
    }

    /** The photo just uploaded, as a temporary preview URL; null when there is none or it cannot be previewed. */
    private function uploadedPhotoUrl(mixed $state): ?string
    {
        $file = is_array($state) ? (reset($state) ?: null) : $state;

        // Between requests the upload is held as its serialised name.
        if (is_string($file) && str_starts_with($file, 'livewire-file:')) {
            $file = TemporaryUploadedFile::createFromLivewire(substr($file, strlen('livewire-file:')));
        }

        if (! $file instanceof TemporaryUploadedFile) {
            return null;
        }

        try {
            return $file->isPreviewable() ? $file->temporaryUrl() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * How the person can be reached, as the summary says it: a user's verified contacts
     * when they have any, else their unverified ones, and otherwise the contacts given at
     * the desk (or, for a donor, those their record claimed), listed without notes.
     *
     * @return list<string>
     */
    private function contactLines(Get $get): array
    {
        $profile = $this->currentProfile();

        if ($profile !== null) {
            $userIds = $profile->users()->pluck('users.id')->all();
            $account = $userIds === [] ? collect() : Contact::query()->whereIn('claiming_user_id', $userIds)->orderBy('id')->get();
            $verified = $account->whereNotNull('verified_at');

            if ($verified->isNotEmpty()) {
                return $verified->map(fn (Contact $contact): string => $contact->contact)->values()->all();
            }

            if ($account->isNotEmpty()) {
                return $account->map(fn (Contact $contact): string => $contact->contact)->values()->all();
            }
        }

        $given = collect([$get('phone'), $get('email')])->filter()->values();
        $answers = $this->contactAnswers();

        // A donor with no account keeps the contacts staff said are still correct, and gains those given.
        return $this->claimsOnFile()
            ->reject(fn (DonorClaimedContact $claim): bool => ($answers[$claim->contact_id] ?? null) === 'remove')
            ->map(fn (DonorClaimedContact $claim): string => $claim->contact->contact)
            ->concat($given)
            ->values()
            ->all();
    }

    /** The address typed for a new person, by name. */
    private function typedAddressLabel(): string
    {
        $place = $this->data['location'] ?? null;

        if (! is_array($place)) {
            return '';
        }

        return collect([$place['barangay'] ?? null, $place['city'] ?? null, $place['province'] ?? null])->filter()->implode(', ');
    }

    /**
     * @return array<string, array{cities: list<string>, barangays: array<string, list<string>>}>
     */
    private function seededProvinces(): array
    {
        $province = (string) ($this->data['location']['province'] ?? 'Leyte');

        return in_array($province, BarangayReference::provinces(), true)
            ? [$province => BarangayReference::provinceTree($province)]
            : [];
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->discardDraftAction(),
            Action::make('back')
                ->label('Back to donations')
                ->link()
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(ListDonationAttempts::getUrl()),
        ];
    }

    public function submit(): void
    {
        $this->forgetTypedDetailsWhenPicked();

        $data = $this->form->getState();
        $user = Filament::auth()->user();
        $staff = $user?->bsfStaffAccount;

        if ($staff === null) {
            throw new \LogicException('No BSF staff account is available for the current user.');
        }

        // R2.8: only places in use are stored, so register the chosen barangay now. Only a new
        // person has one: a person picked from the list keeps the address on file.
        if (blank($data['profile_id'] ?? null)) {
            $place = $data['location'] ?? [];

            if (is_array($place) && BarangayReference::find((string) ($place['province'] ?? ''), (string) ($place['city'] ?? ''), (string) ($place['barangay'] ?? '')) !== null) {
                $data['barangay_id'] = BarangayReference::resolve((string) $place['province'], (string) $place['city'], (string) $place['barangay'])->id;
            }
        }

        try {
            $attempt = app(RecordDonationAttemptAction::class)->handle(
                $data,
                $user,
                $staff,
                Filament::getTenant(),
                ActorRole::forFacilityStaff($staff)->value,
            );
        } catch (ValidationException $exception) {
            // Shown on the field it belongs to, not as a separate notification.
            foreach ($exception->errors() as $field => $messages) {
                $this->addError('data.'.$field, (string) collect($messages)->first());
            }

            return;
        }

        $notification = Notification::make()
            ->success()
            ->title('Donation attempt started')
            ->body($attempt->donor?->profile?->full_name.' is waiting for the interview.');

        // Someone with no account can be given one now, while they are at the desk (R1.16).
        $profile = $attempt->donor?->profile;

        if ($profile !== null && ! $profile->users()->exists() && RegisterAccount::canAccess()) {
            $notification->persistent()->actions([
                Action::make('createAccount')
                    ->label('Create an account')
                    ->button()
                    ->url(RegisterAccount::getUrl(['profile' => $profile->getKey()])),
            ]);
        }

        $notification->send();

        $this->forgetDraft();

        $this->redirect(ListDonationAttempts::getUrl());
    }
}
