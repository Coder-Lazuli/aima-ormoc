<?php

namespace App\Filament\Concerns;

use App\Actions\ContactConflictResolver;
use App\Actions\RegisterAccountAction;
use App\Enums\AccountRole;
use App\Enums\BsfStaffRole;
use App\Enums\ContactAvailability;
use App\Enums\ContactConflictMethod;
use App\Enums\ContactKind;
use App\Enums\ProfileBlockStatus;
use App\Filament\Forms\CodeInput;
use App\Filament\Forms\ProfileDetails;
use App\Models\Contact;
use App\Models\Profile;
use App\Services\Access\GrantableAccess;
use App\Services\AccountLinks\AccountLinkService;
use App\Support\ActorRole;
use App\Support\BarangayReference;
use App\Support\ContactNormalizer;
use App\Support\NameSuffix;
use App\Support\ProfilePickerOption;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * R1.16: the registration wizard shared by the admin panel's Add User page and
 * the facility panel's Register account page. Identity search -> contact (R1.2
 * check on Next) -> accesses to grant -> a password reset link (R1.17). What each
 * panel offers is decided by GrantableAccess, never by the page.
 *
 * The using page provides `canAccess()`, its view and `doneUrl()`.
 *
 * @property-read Schema $form
 */
trait RegistersUsers
{
    /**
     * @var array<string, mixed> | null
     */
    public ?array $data = [];

    /**
     * How long a verified code stays good for releasing the claim at Create.
     */
    private const PROOF_MINUTES = 15;

    /**
     * R1.4: contacts whose one-time code was already verified at step 2, so the
     * prior claim can be released at Create without the 5-minute code still being
     * live. Held in this page's state only (never stored); Locked so the browser
     * cannot set it.
     *
     * @var array<string, array{claimant: int, claimed_at: string, verified_at: string}>
     */
    #[Locked]
    public array $conflictProofs = [];

    /**
     * R1.4: while a fresh claim holds the contact, the contact field is replaced by
     * the claim section. "Use another contact" sets this to bring the field back,
     * prefilled, so a typo can be corrected; the next Next resets it. Pure UI state.
     */
    public bool $editingContact = false;

    /**
     * What the completion screen shows. The initial password lives here only
     * until the actor leaves the screen; it is never stored in plain text.
     *
     * @var array{name: string, contact: string, access: list<string>, password: string}|null
     */
    public ?array $result = null;

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->form->fill($this->formDefaults() + $this->requestedProfile());
    }

    /**
     * A person chosen from the list of people ("Register account"): the wizard starts with them
     * picked, if they have no account and this actor may pick them.
     *
     * @return array<string, int>
     */
    private function requestedProfile(): array
    {
        $profile = Profile::query()->with('users')->find(request()->integer('profile'));

        if ($profile === null || $profile->users->isNotEmpty() || ! $this->canBrowseProfiles() || $this->profileRejection($profile->id) !== null) {
            return [];
        }

        return ['profile_id' => $profile->id];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    Wizard::make($this->steps())
                        // Enter inside a field (the date picker's year box, a name, ...) must not
                        // submit the whole form. The contact field has its own Enter-as-Next.
                        ->extraAlpineAttributes([
                            'x-on:keydown.enter' => 'if ($event.target.matches(\'input:not([type=checkbox]):not([type=radio])\')) { $event.preventDefault() }',
                            // A picked person the server refused: back to the first step.
                            'x-on:wizard-profile-rejected.window' => 'goToStep(getSteps()[0])',
                        ])
                        // Next is disabled while an address list is loading (Alpine store, set by
                        // address-cascade.js) and while its own request runs (wire:loading, limited
                        // to that request). It must NOT disable on other requests: the contact
                        // field refreshes on blur, which would swallow the click that caused the blur.
                        ->nextAction(fn (Action $action): Action => $action
                            // Held until the claim on the contact is settled (code sent and verified).
                            ->disabled(fn (): bool => $this->claimBlocksNext())
                            ->extraAttributes(['wire:loading.attr' => 'disabled', 'x-bind:disabled' => '$store.location?.loading', 'class' => 'wizard-next']))
                        ->submitAction(new HtmlString(Blade::render(<<<'BLADE'
                            <x-filament::button type="submit" size="sm">Create user</x-filament::button>
                            BLADE))),
                ])
                    ->livewireSubmitHandler('submit'),
            ])
            ->statePath('data')
            ->record(new Profile);
    }

    /**
     * Plain facility staff can only give Donor access, so their wizard is shorter:
     * no new profiles and no Access step. Everyone else gets the full wizard.
     *
     * @return list<Step>
     */
    protected function steps(): array
    {
        return $this->donorOnly()
            ? [$this->donorProfileStep(), $this->contactStep(), $this->reviewStep()]
            : [$this->profileStep(), $this->contactStep(), $this->accessStep(), $this->reviewStep()];
    }

    /**
     * True when the actor may grant Donor and nothing else (R1.16, R3.3).
     */
    public function donorOnly(): bool
    {
        $actor = Filament::auth()->user();
        $grantable = app(GrantableAccess::class);

        return $actor !== null
            && ! $grantable->canGrantAppAdmin($actor)
            && $grantable->facilitiesFor($actor)->isEmpty();
    }

    /**
     * Step 1 for donor-only actors: pick a donor who has no user account yet. There
     * is nothing to create here; the donor record already exists (R4.1, R4.5).
     */
    private function donorProfileStep(): Step
    {
        return Step::make('Donor')
            ->description('Find the donor to register')
            ->schema([
                Select::make('profile_id')
                    ->label('Donor')
                    ->helperText('Search donors who do not have a user account yet.')
                    ->placeholder('Search by name…')
                    ->searchable()
                    ->allowHtml()
                    ->required()
                    // Not live. Choosing a person moves the wizard on at once, in the browser, and
                    // asks the server to check the choice in the background; if it is refused the
                    // wizard comes back to this step with the reason (see checkPickedProfile()).
                    ->afterStateUpdatedJs(<<<'JS'
                        const wizard = document.querySelector('[x-data^="wizardSchemaComponent"]');
                        let person = null;
                        if ($state) {
                            const select = wizard?.querySelector('[x-data^="selectFormComponent"]');
                            const holder = document.createElement('div');
                            holder.innerHTML = select ? Alpine.$data(select).select.getSelectedOptionLabel(String($state)) : '';
                            const node = holder.querySelector('[data-person-name]');
                            if (node) person = { name: node.dataset.personName, avatar: node.dataset.personAvatar };
                        }
                        window.dispatchEvent(new CustomEvent('person-picked', { detail: person }));
                        if ($state) {
                            if (wizard) Alpine.$data(wizard).goToNextStep();
                            $wire.checkPickedProfile();
                        }
                        JS)
                    ->getSearchResultsUsing(fn (string $search): array => app(RegisterAccountAction::class)
                        ->searchProfiles($search, includeBirthdate: false, donorsOnly: true)
                        ->mapWithKeys(fn (Profile $profile): array => [$profile->id => $this->profileOptionHtml($profile)])
                        ->all())
                    ->getOptionLabelUsing(fn (int $value): string => ($profile = Profile::query()->find($value)) !== null
                        ? $this->profileOptionHtml($profile, compact: true)
                        : '')
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if ($value !== null && ($message = $this->profileRejection((int) $value)) !== null) {
                            $fail($message);
                        }
                    }),
            ]);
    }

    /**
     * Why a picked profile cannot be registered, or null when it can: it already has
     * a user account, or (for a donor-only actor) it has no donor record.
     */
    private function profileRejection(int $profileId): ?string
    {
        if (Profile::query()->find($profileId)?->users()->exists()) {
            return $this->donorOnly() ? 'This person already has a user account.' : 'This profile already has an account linked to it.';
        }

        // Someone who cannot browse donors (a blood station administrator) gets a profile only by
        // typing the person's details, which carries over the matching one (carryOverExistingProfile()).
        if (! $this->canBrowseProfiles() && $this->typedProfile()?->id !== $profileId) {
            return 'Enter the person\'s details to register them.';
        }

        if ($this->donorOnly() && ! RegisterAccountAction::donorRecordExists($profileId)) {
            return RegisterAccountAction::donorRecordMessage();
        }

        return null;
    }

    /**
     * Called by the browser right after a person is picked, which has already moved the
     * wizard on to the contact step. If the pick is refused, the wizard is sent back to
     * the first step and the reason shown under the select.
     */
    public function checkPickedProfile(): void
    {
        $this->resetErrorBag('data.profile_id');

        $profileId = $this->data['profile_id'] ?? null;
        $message = filled($profileId) ? $this->profileRejection((int) $profileId) : null;

        if ($message === null) {
            if (filled($profileId)) {
                $this->noticeIfBlocked(Profile::query()->findOrFail($profileId));
            }

            return;
        }

        $this->data['profile_id'] = null;
        $this->addError('data.profile_id', $message);
        $this->dispatch('wizard-profile-rejected');
    }

    /**
     * Whether the actor may search people who have no account yet: a blood bank. Donors are not a
     * blood station's to browse (R4.4), nor an app admin's (R1.18), so they only type details.
     */
    private function canBrowseProfiles(): bool
    {
        $actor = Filament::auth()->user();
        $grantable = app(GrantableAccess::class);

        return $actor !== null && ! $grantable->isActiveAppAdmin($actor) && $grantable->canGrantDonor($actor);
    }

    /** The profile the typed identity matches, if there is one. */
    private function typedProfile(): ?Profile
    {
        return Profile::findByIdentity(
            (string) ($this->data['last_name'] ?? ''),
            (string) ($this->data['first_name'] ?? ''),
            (string) ($this->data['middle_name'] ?? ''),
            (string) ($this->data['suffix'] ?? ''),
            (string) ($this->data['sex'] ?? ''),
            is_string($this->data['birthdate'] ?? null) ? $this->data['birthdate'] : null,
        );
    }

    private function profileIsBlocked(mixed $profileId): bool
    {
        return filled($profileId) && Profile::query()->whereKey($profileId)->where('block_status', ProfileBlockStatus::Blocked->value)->exists();
    }

    /** Tell the staff member a matched person is blocked, and what registering them does. */
    private function noticeIfBlocked(Profile $profile): void
    {
        if ($profile->block_status !== ProfileBlockStatus::Blocked) {
            return;
        }

        Notification::make()
            ->warning()
            ->title('This person\'s profile is blocked')
            ->body('Confirm on the Review step that they asked to be registered to unblock it. Otherwise it stays blocked.')
            ->persistent()
            ->send();
    }

    private function profileStep(): Step
    {
        return Step::make('Profile')
            ->description('Find the person, or create their profile')
            // A typed identity that matches someone already registered without an
            // account is carried over to the contact step, which names them.
            ->afterValidation(fn () => $this->carryOverExistingProfile())
            ->schema([
                Select::make('profile_id')
                    ->label('Existing profile')
                    ->visible(fn (): bool => $this->canBrowseProfiles())
                    // Hidden for a blood station administrator, yet the profile carried over from the
                    // typed details still has to reach the submit.
                    ->dehydratedWhenHidden()
                    ->helperText('Search people who do not have a user account yet. Leave empty to create a new profile.')
                    ->placeholder('Search by name…')
                    ->searchable()
                    // Each result is a row with the person's picture, so they can be told apart at a glance.
                    ->allowHtml()
                    // Not live. Choosing a person moves the wizard on at once, in the browser, and
                    // asks the server to check the choice in the background; if it is refused the
                    // wizard comes back to this step with the reason (see checkPickedProfile()).
                    ->afterStateUpdatedJs(<<<'JS'
                        const wizard = document.querySelector('[x-data^="wizardSchemaComponent"]');
                        let person = null;
                        if ($state) {
                            const select = wizard?.querySelector('[x-data^="selectFormComponent"]');
                            const holder = document.createElement('div');
                            holder.innerHTML = select ? Alpine.$data(select).select.getSelectedOptionLabel(String($state)) : '';
                            const node = holder.querySelector('[data-person-name]');
                            if (node) person = { name: node.dataset.personName, avatar: node.dataset.personAvatar };
                        }
                        window.dispatchEvent(new CustomEvent('person-picked', { detail: person }));
                        if ($state) {
                            if (wizard) Alpine.$data(wizard).goToNextStep();
                            $wire.checkPickedProfile();
                        }
                        JS)
                    ->getSearchResultsUsing(fn (string $search): array => app(RegisterAccountAction::class)
                        ->searchProfiles($search, includeBirthdate: false)
                        ->mapWithKeys(fn (Profile $profile): array => [$profile->id => $this->profileOptionHtml($profile)])
                        ->all())
                    ->getOptionLabelUsing(fn (int $value): string => ($profile = Profile::query()->find($value)) !== null
                        ? $this->profileOptionHtml($profile, compact: true)
                        : '')
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if ($value !== null && ($message = $this->profileRejection((int) $value)) !== null) {
                            $fail($message);
                        }
                    }),

                Section::make('New User')
                    ->description('Fill in the identity details of the person.')
                    ->columns(2)
                    // In the browser, not on the server: the select is not live, so clearing a pick
                    // has to bring this form back without a request.
                    ->visibleJs('! $get(\'profile_id\')')
                    ->schema(ProfileDetails::fields(
                        required: fn (Get $get): bool => blank($get('profile_id')),
                        seed: fn (): array => $this->seededProvinces(),
                        // Someone who already has a user account cannot be added again, so stop
                        // here. Someone registered without one is carried over instead.
                        birthdateRule: fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            if (filled($get('profile_id'))) {
                                return;
                            }

                            $existing = Profile::findByIdentity((string) $get('last_name'), (string) $get('first_name'), (string) $get('middle_name'), (string) $get('suffix'), (string) $get('sex'), is_string($value) ? $value : null);

                            if ($existing !== null && $existing->users()->exists()) {
                                $fail(RegisterAccountAction::duplicateIdentityMessage($existing));
                            }
                        },
                    )),
            ]);
    }

    /**
     * Full name, sex and birthdate: enough to tell two people with the same name apart.
     */
    private function profileOptionLabel(Profile $profile): string
    {
        $sex = $profile->sex instanceof \BackedEnum ? $profile->sex->value : (string) $profile->sex;
        $birthdate = $profile->birthdate !== null ? Carbon::parse($profile->birthdate)->format('M j, Y') : 'no birthdate';

        return "{$profile->full_name} · ".ucfirst(strtolower($sex))." · {$birthdate}";
    }

    /**
     * One search result: the picture, the full name and, beneath it, sex and
     * birthdate. Rows are taller on purpose so the picture is clear; the chosen
     * value in the closed field is a compact single line. A blocked person (R2.2)
     * is marked, so staff see it before picking them. Every value is escaped,
     * because the select renders this as HTML.
     */
    private function profileOptionHtml(Profile $profile, bool $compact = false): string
    {
        return ProfilePickerOption::html($profile, $compact);
    }

    /**
     * After step 1 validates: if the typed identity is someone already registered
     * without a user account, select that profile so step 2 (which names the
     * person) and the review show them, instead of creating a second profile.
     */
    private function carryOverExistingProfile(): void
    {
        if (filled($this->data['profile_id'] ?? null)) {
            return;
        }

        $existing = $this->typedProfile();

        if ($existing === null || $existing->users()->exists()) {
            return;
        }

        $this->data['profile_id'] = $existing->id;

        // Whoever registers a blocked person is told so (without naming them); the block is not a secret from staff.
        $this->noticeIfBlocked($existing);

        // A blood station administrator is not told who was matched: that would confirm a donor.
        if (! $this->canBrowseProfiles()) {
            return;
        }

        Notification::make()
            ->info()
            ->title('Existing person matched')
            ->body($this->profileOptionLabel($existing).' is already registered without a user account. The account will be created for them.')
            ->send();
    }

    private function contactStep(): Step
    {
        return Step::make('Contact')
            ->description('Email or mobile number the user logs in with')
            ->schema([
                View::make('filament.forms.person-header')
                    ->viewData(fn (Get $get): array => [
                        'name' => $this->subjectName($get),
                        'avatar' => $this->subjectAvatar($get),
                    ]),

                ViewField::make('contact')
                    ->view('filament.forms.contact-input')
                    ->viewData(fn (Get $get): array => ['hint' => $this->contactHint((string) $get('contact'))])
                    ->columnSpanFull()
                    // Replaced by the claim section while a fresh claim holds this contact, so it
                    // cannot be edited after a code was sent or verified.
                    ->visible(fn (Get $get): bool => $this->editingContact || $this->conflictMethod((string) $get('contact')) !== ContactConflictMethod::Otp)
                    // Hidden, it still has its value: the contact is what gets claimed at Create.
                    ->dehydratedWhenHidden()
                    ->required()
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        if (! is_string($value) || trim($value) === '') {
                            return;
                        }

                        if (ContactNormalizer::parse($value) === null) {
                            $fail('Enter a valid email address or Philippine mobile number (e.g. +63 912 345 6789).');

                            return;
                        }

                        if (app(RegisterAccountAction::class)->contactAvailability(ContactNormalizer::canonical($value)) === ContactAvailability::VerifiedElsewhere) {
                            $fail('That contact is verified to another account, so it cannot be claimed.');

                            return;
                        }

                        // R1.4: a claim older than 24h needs nothing from the actor, so the
                        // wizard simply continues and the override happens at submit. A fresher
                        // one needs the code, so stay here; the same response reveals the
                        // conflict section, and no request is needed while typing.
                        $this->checkFreshClaim($value, $get('conflict_otp'), $fail);
                    }),

                Section::make('Contact claim conflict')
                    ->visible(fn (Get $get): bool => ! $this->editingContact && $this->conflictMethod((string) $get('contact')) === ContactConflictMethod::Otp)
                    ->footerActions([$this->useAnotherContactAction()])
                    ->schema([
                        Text::make(fn (Get $get): string => 'Contact: '.(ContactNormalizer::parse((string) $get('contact'))['display'] ?? (string) $get('contact')))
                            ->weight('medium'),

                        Text::make('Code verified. The earlier claim on this contact is released when you create the user.')
                            ->visible(fn (Get $get): bool => $this->hasProofFor((string) $get('contact'))),

                        // The Send button with a countdown to when a new code can be sent.
                        View::make('filament.forms.code-send')
                            ->viewData(fn (Get $get): array => [
                                'expiresAt' => $this->liveCodeExpiry((string) $get('contact')),
                                'proven' => $this->hasProofFor((string) $get('contact')),
                                'method' => 'sendConflictCode',
                                'idleMessage' => 'Another account claimed this contact less than 24 hours ago. Send a code to the contact and enter it here.',
                            ]),

                        CodeInput::make('conflict_otp')
                            ->callOnComplete('verifyConflictCode')
                            ->label('Code sent to the contact')
                            ->helperText('Enter what the person registering reads from their own phone or inbox.')
                            ->validationMessages(['required' => 'Another account claimed this contact less than 24 hours ago. Send a code to the contact and enter it here.'])
                            // Shown once a code has been sent; before that there is nothing to enter.
                            ->visible(fn (Get $get): bool => ! $this->hasProofFor((string) $get('contact')) && $this->liveCodeExpiry((string) $get('contact')) !== null)
                            ->required(fn (Get $get): bool => ! $this->hasProofFor((string) $get('contact')))
                            // The contact field is hidden here, so its rules do not run: check the code from this field.
                            ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                $this->checkFreshClaim((string) $get('contact'), $value, $fail);
                            }),
                    ]),
            ]);
    }

    /**
     * R1.16: nothing is created until the actor has seen the whole picture.
     */
    private function reviewStep(): Step
    {
        return Step::make('Review')
            ->description('Check everything before creating the user')
            ->schema([
                View::make('filament.forms.account-review')
                    ->viewData(fn (Get $get): array => $this->reviewData($get)),

                // Registering a blocked person unblocks their profile, so the person has to have asked for it.
                Checkbox::make('unblock_blocked')
                    ->label('This person asked to be registered. Registering them unblocks their profile.')
                    ->visible(fn (Get $get): bool => $this->profileIsBlocked($get('profile_id')))
                    ->accepted(fn (Get $get): bool => $this->profileIsBlocked($get('profile_id')))
                    ->validationMessages(['accepted' => 'Confirm that the person asked to be registered, or leave their profile blocked.']),
            ]);
    }

    /**
     * @return array{person: array<string, string>, existing: bool, contact: array{value: string, kind: string}|null, conflict: string|null, access: list<string>}
     */
    private function reviewData(Get $get): array
    {
        $existing = filled($get('profile_id'));
        $profile = $existing ? Profile::query()->with('barangay.cityMunicipality.province')->find($get('profile_id')) : null;

        if ($profile !== null) {
            [$last, $first, $middle, $suffix] = [$profile->last_name, $profile->first_name, $profile->middle_name, $profile->suffix];
            $sex = $profile->sex instanceof \BackedEnum ? $profile->sex->value : (string) $profile->sex;
            $birthdate = $profile->birthdate;
            $address = collect([
                $profile->barangay?->name,
                $profile->barangay?->cityMunicipality?->name,
                $profile->barangay?->cityMunicipality?->province?->name,
            ])->filter()->implode(', ');
        } else {
            [$last, $first, $middle, $suffix] = [$get('last_name'), $get('first_name'), $get('middle_name'), $get('suffix')];
            $sex = (string) $get('sex');
            $birthdate = $get('birthdate');
            $address = collect([$get('location.barangay'), $get('location.city'), $get('location.province')])->filter()->implode(', ');
        }

        $parsed = ContactNormalizer::parse((string) $get('contact'));
        $method = $this->conflictMethod((string) $get('contact'));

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
            'existing' => $existing,
            'avatar' => $profile?->avatar_url ?? Profile::defaultAvatarUrl(),
            'contact' => $parsed === null ? null : ['value' => $parsed['display'], 'kind' => $parsed['kind']->getLabel()],
            'conflict' => match ($method) {
                ContactConflictMethod::Stale => 'An older unverified claim on this contact by another account will be replaced.',
                ContactConflictMethod::Otp => 'The recent claim on this contact by another account will be replaced when the user is created (the code is verified first).',
                default => null,
            },
            'access' => $this->accessLabels($this->donorOnly() ? ['donor'] : $this->selectedAccess($get('access')), [
                'bsf_verified_id' => $get('bsf_verified_id'),
                'bsf_role' => $get('bsf_role'),
            ]),
        ];
    }

    private function accessStep(): Step
    {
        $grantable = app(GrantableAccess::class);

        return Step::make('Access')
            ->description('What this person may sign in as')
            ->afterValidation(fn () => $this->requireAccess())
            ->schema([
                // One switch per access. None of them is live: switching must not call the
                // server, so the role field below shows or hides in the browser (visibleJs).
                Section::make('Access to grant')
                    ->description('Each switch creates an account of that kind for this person.')
                    ->schema([
                        Group::make([
                            Toggle::make('app_admin')
                                ->label('App Administrator')
                                ->visible(fn (): bool => $grantable->canGrantAppAdmin(Filament::auth()->user())),

                            // Offered to anyone who may grant it, but disabled with the reason when there
                            // is no active verified facility to grant it for.
                            Toggle::make('bsf_staff')
                                ->label('BSF Staff')
                                ->visible(fn (): bool => $grantable->mayGrantBsfStaff(Filament::auth()->user()))
                                ->disabled(fn (): bool => $grantable->facilitiesFor(Filament::auth()->user())->isEmpty())
                                ->helperText(fn (): ?string => $grantable->facilitiesFor(Filament::auth()->user())->isEmpty()
                                    ? 'There is no active verified facility to grant access for.'
                                    : null),

                            // Shown but disabled, with the reason, for someone with no donor record:
                            // hiding it would leave staff wondering where Donor went.
                            Toggle::make('donor')
                                ->label('Donor')
                                ->visible(fn (): bool => $grantable->canGrantDonor(Filament::auth()->user()))
                                ->disabled(fn (Get $get): bool => ! $this->hasDonorRecord($get))
                                ->helperText(fn (Get $get): ?string => $this->hasDonorRecord($get)
                                    ? null
                                    : 'Needs an existing donor record, created at a first donation attempt. This person has none yet.'),
                        ])
                            ->statePath('access')
                            ->columns(['default' => 1, 'md' => 3]),
                    ]),

                // Shown by the browser while BSF Staff is on, so switching it asks the server for nothing.
                Section::make('BSF Staff access')
                    ->visibleJs('$get(\'access.bsf_staff\')')
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        Select::make('bsf_verified_id')
                            ->label('Facility')
                            ->options(fn (): array => $grantable->facilitiesFor(Filament::auth()->user())
                                ->mapWithKeys(fn ($facility): array => [$facility->id => $facility->display_name])
                                ->all())
                            ->searchable()
                            ->selectablePlaceholder(false)
                            // First facility (alphabetical) unless the actor picks another.
                            ->default(fn (): ?int => $grantable->facilitiesFor(Filament::auth()->user())->first()?->id)
                            // The facilities ship with the page, so opening the list asks the server for nothing.
                            ->dynamicOptions(false)
                            // Only someone who can choose between facilities is asked; a facility
                            // administrator's is their own, kept from the default below.
                            ->visibleJs($grantable->facilitiesFor(Filament::auth()->user())->count() > 1 ? 'true' : 'false')
                            // Hidden by the browser until BSF Staff is on, so the server cannot know
                            // to require it up front: show the mark always, validate when it applies.
                            ->markAsRequired()
                            ->required(fn (Get $get): bool => $this->grantsBsfStaff($get('access'))),

                        Select::make('bsf_role')
                            ->label('Role at the facility')
                            ->options(BsfStaffRole::class)
                            ->selectablePlaceholder(false)
                            ->default(BsfStaffRole::Staff->value)
                            ->markAsRequired()
                            ->required(fn (Get $get): bool => $this->grantsBsfStaff($get('access'))),
                    ]),
            ]);
    }

    private function grantsBsfStaff(mixed $access): bool
    {
        return in_array('bsf_staff', $this->selectedAccess($access), true);
    }

    /**
     * The switched-on accesses as a list. The form holds a map of switches
     * (`['donor' => true, 'app_admin' => false]`); a list passes through.
     *
     * @return list<string>
     */
    private function selectedAccess(mixed $access): array
    {
        $access = (array) $access;

        return array_is_list($access)
            ? array_values($access)
            : array_keys(array_filter($access));
    }

    private function hasDonorRecord(Get $get): bool
    {
        return RegisterAccountAction::donorRecordExists(filled($get('../profile_id')) ? (int) $get('../profile_id') : null);
    }

    /**
     * At least one access, and Donor only for someone with a donor record.
     *
     * @throws ValidationException
     */
    private function requireAccess(): void
    {
        $selected = $this->selectedAccess($this->data['access'] ?? []);

        $message = match (true) {
            $selected === [] => 'Choose at least one access to grant.',
            in_array('bsf_staff', $selected, true) && app(GrantableAccess::class)->facilitiesFor(Filament::auth()->user())->isEmpty() => 'There is no active verified facility to grant access for.',
            in_array('donor', $selected, true) && ! RegisterAccountAction::donorRecordExists(filled($this->data['profile_id'] ?? null) ? (int) $this->data['profile_id'] : null) => RegisterAccountAction::donorRecordMessage(),
            default => null,
        };

        if ($message !== null) {
            throw ValidationException::withMessages(['data.access' => $message, 'data.access.donor' => $message]);
        }
    }

    /**
     * Who the contact is for: the picked profile, or the identity just typed in step 1.
     */
    private function subjectName(Get $get): string
    {
        if (filled($get('profile_id'))) {
            return Profile::query()->find($get('profile_id'))?->full_name ?? 'the person';
        }

        $name = trim(implode(' ', array_filter([
            $get('first_name'),
            $get('middle_name'),
            $get('last_name'),
            $get('suffix'),
        ], fn (mixed $part): bool => filled($part))));

        return $name !== '' ? $name : 'the person';
    }

    /**
     * The picture of whoever the account is for: the picked profile's (its stored
     * photo, else the default), or the default for a person not created yet.
     */
    private function subjectAvatar(Get $get): string
    {
        if (filled($get('profile_id'))) {
            return Profile::query()->find($get('profile_id'))?->avatar_url ?? Profile::defaultAvatarUrl();
        }

        return Profile::defaultAvatarUrl();
    }

    private function contactHint(string $value): ?string
    {
        if (ContactNormalizer::parse($value) === null) {
            return null;
        }

        $value = ContactNormalizer::canonical($value);

        return match (app(RegisterAccountAction::class)->contactAvailability($value)) {
            ContactAvailability::Available => 'Available — this contact can be claimed.',
            ContactAvailability::VerifiedElsewhere => 'Blocked — already verified to another account.',
            ContactAvailability::UnverifiedConflict => $this->conflictMethod($value) === ContactConflictMethod::Stale
                ? 'An older unverified claim by another account will be replaced.'
                : 'Another account claimed this recently; a code is needed.',
        };
    }

    private function isConflict(string $value): bool
    {
        $value = ContactNormalizer::canonical($value);

        return $value !== ''
            && app(RegisterAccountAction::class)->contactAvailability($value) === ContactAvailability::UnverifiedConflict;
    }

    /**
     * How a contested contact is settled, from the claim's current age: Stale
     * (older than 24h, replaced without a code), Otp (fresher, needs the code
     * sent to the contact), or null when nobody holds an unsettled claim. Always
     * read from the stored claim, never from the form, so it stays right if the
     * claim changes between Next and submit.
     */
    private function conflictMethod(string $value): ?ContactConflictMethod
    {
        $contact = Contact::query()->where('contact', ContactNormalizer::canonical($value))->first();

        return $contact === null
            ? null
            : (app(ContactConflictResolver::class)->availableMethods($contact)[0] ?? null);
    }

    /**
     * The claim section is showing and no valid proof exists yet, so the actor has
     * to send the code and have it verified before moving on.
     */
    public function claimBlocksNext(): bool
    {
        $contact = (string) ($this->data['contact'] ?? '');

        return ! $this->editingContact
            && $this->conflictMethod($contact) === ContactConflictMethod::Otp
            && ! $this->hasProofFor($contact);
    }

    private function contestedContact(string $value): ?Contact
    {
        return Contact::query()->where('contact', ContactNormalizer::canonical($value))->first();
    }

    /**
     * Step 2's check for a fresh claim: with no valid proof yet, the code must be
     * entered and correct. A correct code is remembered as a proof (nothing is
     * released yet); a wrong or expired one stops Next with the reason.
     */
    /**
     * Called when the six digits are complete: checks the code now, so a correct
     * one shows as verified and the actor presses Next, and a wrong one shows its
     * reason under the boxes.
     */
    public function verifyConflictCode(): void
    {
        $this->resetErrorBag('data.conflict_otp');

        $this->checkFreshClaim((string) ($this->data['contact'] ?? ''), $this->data['conflict_otp'] ?? null, function (string $message): void {
            $this->addError('data.conflict_otp', $message);
        });
    }

    private function checkFreshClaim(string $value, mixed $code, Closure $fail): void
    {
        // Next was pressed: show the claim section again if the contact is still held.
        $this->editingContact = false;

        if ($this->conflictMethod($value) !== ContactConflictMethod::Otp) {
            return;
        }

        $contact = $this->contestedContact($value);

        if ($this->hasValidProof($contact)) {
            return;
        }

        if (blank($code)) {
            $fail('Another account claimed this contact less than 24 hours ago. Send the code to the contact and enter it below.');

            return;
        }

        try {
            app(ContactConflictResolver::class)->checkOtp($contact, (string) $code);
        } catch (ValidationException $exception) {
            $fail((string) collect($exception->errors())->flatten()->first());

            return;
        }

        $this->conflictProofs[$contact->contact] = [
            'claimant' => (int) $contact->claiming_user_id,
            'claimed_at' => (string) $contact->user_claimed_at?->toIso8601String(),
            'verified_at' => now()->toIso8601String(),
        ];
    }

    /**
     * A proof counts only while it is recent and the claim it was made for is
     * unchanged (same holder, same claim time); otherwise the code is asked for again.
     */
    private function hasValidProof(?Contact $contact): bool
    {
        $proof = $contact === null ? null : ($this->conflictProofs[$contact->contact] ?? null);

        return $proof !== null
            && Carbon::parse($proof['verified_at'])->greaterThan(now()->subMinutes(self::PROOF_MINUTES))
            && $proof['claimant'] === (int) $contact->claiming_user_id
            && $proof['claimed_at'] === (string) $contact->user_claimed_at?->toIso8601String();
    }

    private function hasProofFor(string $value): bool
    {
        return $this->hasValidProof($this->contestedContact($value));
    }

    /**
     * When the code already sent to this contact expires, or null when none is live.
     */
    private function liveCodeExpiry(string $value): ?Carbon
    {
        $expiry = Contact::query()->where('contact', ContactNormalizer::canonical($value))->first()?->claim_otp_expiry;

        return $expiry !== null && $expiry->isFuture() ? $expiry : null;
    }

    protected function useAnotherContactAction(): Action
    {
        return Action::make('useAnotherContact')
            ->label('Use another contact')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->action(function (): void {
                // Brings the contact field back, prefilled, in place of the claim section.
                $this->editingContact = true;
            });
    }

    /**
     * Send the code to the contested contact (R1.4). Called by the Send button in the claim
     * section; the resend cooldown and the staff member's own hourly limit apply.
     */
    public function sendConflictCode(): void
    {
        $contactValue = ContactNormalizer::canonical((string) ($this->data['contact'] ?? ''));
        $contact = Contact::query()->where('contact', $contactValue)->first();

        if ($contact === null) {
            return;
        }

        try {
            app(ContactConflictResolver::class)->issueOtp($contact, Filament::auth()->user());
        } catch (ValidationException $exception) {
            Notification::make()
                ->warning()
                ->title('Code not sent')
                ->body(collect($exception->errors())->flatten()->first())
                ->send();

            return;
        }

        Notification::make()
            ->success()
            ->title('Code sent to the contact')
            ->send();
    }

    /**
     * The form's starting state. `form->fill([...])` replaces every field's own
     * default, so each default the form needs has to be listed here, not only on
     * the field: Male, the youngest allowed birthdate, Leyte / Ormoc City / its
     * first barangay, the actor's first grantable facility, and the Staff role.
     *
     * @return array<string, mixed>
     */
    private function formDefaults(): array
    {
        return [
            ...ProfileDetails::defaults(),
            'bsf_verified_id' => app(GrantableAccess::class)->facilitiesFor(Filament::auth()->user())->first()?->id,
            'bsf_role' => BsfStaffRole::Staff->value,
        ];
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

    public function submit(): void
    {
        $data = $this->form->getState();
        $actor = Filament::auth()->user();
        $actorRole = app(GrantableAccess::class)->isActiveAppAdmin($actor)
            ? AccountRole::AppAdministrator->value
            : ActorRole::forFacilityStaff($actor->bsfStaffAccount)->value;

        $parsedContact = ContactNormalizer::parse((string) $data['contact'])
            ?? throw ValidationException::withMessages(['data.contact' => 'Enter a valid email address or Philippine mobile number.']);
        $contactValue = $parsedContact['value'];
        $method = $this->resolveConflict($contactValue, $data, $actor, $actorRole);

        if (blank($data['profile_id'] ?? null)) {
            // R2.8: only places in use are stored, so register the chosen barangay now.
            $data['barangay_id'] = BarangayReference::resolve(
                (string) $data['location']['province'],
                (string) $data['location']['city'],
                (string) $data['location']['barangay'],
            )->id;
        }

        $access = $this->donorOnly() ? ['donor'] : $this->selectedAccess($data['access'] ?? []);

        if (! $this->donorOnly()) {
            $this->requireAccess();
        }

        if ($this->donorOnly() && blank($data['profile_id'] ?? null)) {
            throw ValidationException::withMessages(['data.profile_id' => 'Choose a donor.']);
        }

        if ($this->profileIsBlocked($data['profile_id'] ?? null) && ! (bool) ($data['unblock_blocked'] ?? false)) {
            throw ValidationException::withMessages(['data.unblock_blocked' => RegisterAccountAction::blockedProfileMessage()]);
        }

        $user = app(RegisterAccountAction::class)->handle(
            [
                ...$data,
                'contacts' => [['kind' => $parsedContact['kind']->value, 'contact' => $contactValue]],
                'access' => [
                    'donor' => in_array('donor', $access, true),
                    'app_admin' => in_array('app_admin', $access, true),
                    'bsf_staff' => $this->grantsBsfStaff($access)
                        ? ['bsf_verified_id' => $data['bsf_verified_id'], 'role' => $data['bsf_role']]
                        : null,
                ],
            ],
            actor: $actor,
            actorRole: $actorRole,
        );

        if ($method !== null && $method !== ContactConflictMethod::Stale) {
            app(RegisterAccountAction::class)->adoptVerifiedContact(
                Contact::query()->where('contact', $contactValue)->firstOrFail(),
                $user,
            );
        }

        $this->conflictProofs = [];
        $this->editingContact = false;

        // R1.17: nobody is given a password. An email gets a link to choose their own.
        // A failed delivery is reported, not fatal: the account exists and staff can send
        // the link again from the Accounts list. A mobile number is sent nothing, since carriers
        // may filter a link in a text: the person asks for a code on Forgot password (R1.9).
        $byCode = $parsedContact['kind'] === ContactKind::PhoneNumber;
        $linkSent = false;

        if (! $byCode) {
            $linkSent = true;

            try {
                app(AccountLinkService::class)->send(
                    $user,
                    Contact::query()->where('contact', $contactValue)->firstOrFail(),
                    $actor,
                    registration: true,
                );
            } catch (Throwable $exception) {
                report($exception);
                $linkSent = false;
            }
        }

        $this->result = [
            'name' => (string) $user->name,
            'contact' => $parsedContact['display'],
            'access' => $this->accessLabels($access, $data),
            'link_sent' => $linkSent,
            'by_code' => $byCode,
            'link_hours' => (int) config('account-links.activation_hours'),
            'code_minutes' => (int) config('account-links.code_minutes'),
        ];

        $this->form->fill($this->formDefaults());
    }

    /**
     * Settle a contested contact before registering (R1.4). Returns the
     * method used, or null when the contact was not in conflict.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveConflict(string $contactValue, array $data, mixed $actor, string $actorRole): ?ContactConflictMethod
    {
        if (! $this->isConflict($contactValue)) {
            return null;
        }

        $contact = Contact::query()->where('contact', $contactValue)->firstOrFail();
        $resolver = app(ContactConflictResolver::class);
        $method = $resolver->availableMethods($contact)[0] ?? null;

        match ($method) {
            ContactConflictMethod::Stale => $resolver->overrideStale($contact, $actor, $actorRole),
            ContactConflictMethod::Otp => $this->hasValidProof($contact)
                ? $resolver->overrideProven($contact, $actor, $actorRole)
                : $resolver->verifyOtp($contact, (string) ($data['conflict_otp'] ?? ''), $actor, $actorRole),
            default => null,
        };

        return $method;
    }

    /**
     * @param  list<string>  $access
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function accessLabels(array $access, array $data): array
    {
        $labels = [];

        if (in_array('app_admin', $access, true)) {
            $labels[] = 'App Administrator';
        }

        if ($this->grantsBsfStaff($access)) {
            $facility = app(GrantableAccess::class)
                ->facilitiesFor(Filament::auth()->user())
                ->firstWhere('id', (int) $data['bsf_verified_id']);
            $role = $data['bsf_role'] instanceof BsfStaffRole
                ? $data['bsf_role']
                : BsfStaffRole::tryFrom((string) $data['bsf_role']);

            $labels[] = 'BSF '.Str::title(strtolower($role?->value ?? 'staff')).' — '.($facility?->display_name ?? 'facility');
        }

        if (in_array('donor', $access, true)) {
            $labels[] = 'Donor';
        }

        return $labels;
    }

    public function registerAnother(): void
    {
        $this->conflictProofs = [];
        $this->editingContact = false;
        $this->result = null;
        $this->form->fill($this->formDefaults());
    }
}
