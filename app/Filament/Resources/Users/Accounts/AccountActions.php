<?php

namespace App\Filament\Resources\Users\Accounts;

use App\Actions\BlockProfileAction;
use App\Actions\ChangeAppAdminAccountStateAction;
use App\Actions\ChangeBsfStaffAccountStateAction;
use App\Actions\RegisterAccountAction;
use App\Actions\ReleaseContactAction;
use App\Actions\ReplaceContactAction;
use App\Actions\UnblockProfileAction;
use App\Actions\UpdateDonorAccountStatusAction;
use App\Actions\UpdateProfileAction;
use App\Actions\VerifyContactAction;
use App\Enums\AccountRole;
use App\Enums\BsfStaffRole;
use App\Enums\ContactConflictMethod;
use App\Enums\DonationAttemptStatus;
use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Filament\FacilityMark;
use App\Filament\Forms\CodeInput;
use App\Filament\Forms\ConfirmStep;
use App\Filament\Forms\PersonNameInput;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\DonationAttempt;
use App\Models\Profile;
use App\Models\User;
use App\Rules\GenerationalSuffix;
use App\Services\Access\GrantableAccess;
use App\Services\Access\ManageableAccounts;
use App\Services\AccountLinks\AccountLinkService;
use App\Support\ActorRole;
use App\Support\BarangayReference;
use App\Support\ContactNormalizer;
use App\Support\DonorAge;
use App\Support\RevokedContacts;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * R1.18: the actions on a person's account, defined once and offered where the
 * list and the details page need them. What is shown comes from the policies and
 * ManageableAccounts; the actions behind them re-check the same rules.
 */
class AccountActions
{
    /**
     * R1.21: the one "Send password reset link", whether the person is choosing a first
     * password or resetting one. The staff member picks which of the contacts a link may go
     * to (a verified one when the person has any, otherwise any they hold); with only one
     * to pick from, it is simply named. The server checks the choice again when sending.
     */
    public static function sendLink(): Action
    {
        return AccountAction::make('sendLink')
            ->label('Send password reset link')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->modalHeading('Send password reset link')
            ->modalSubmitActionLabel('Send link')
            ->modalDescription(fn (User $record): string => 'The link is valid for '
                .($record->activation_pending ? config('account-links.activation_hours').' hours' : config('account-links.reset_minutes').' minutes')
                .' and works once. Any earlier link stops working.')
            ->visible(fn (User $record): bool => $record->profile?->block_status !== ProfileBlockStatus::Blocked
                && app(ManageableAccounts::class)->canManage(Filament::auth()->user(), $record))
            ->disabled(fn (User $record): bool => self::linkContacts($record)->isEmpty())
            ->tooltip(fn (User $record): ?string => self::linkContacts($record)->isNotEmpty() ? null : (self::eligibleContacts($record)->isEmpty()
                ? 'This person has no contact to send the link to.'
                : 'A mobile number is sent no link. Ask the person to use Forgot password with their number: a code is texted to them.'))
            ->schema(function (User $record): array {
                $eligible = self::linkContacts($record);

                return [
                    Text::make(fn (): string => 'Sent to '.($eligible->first()?->contact ?? 'this person\'s contact').'.')
                        ->visible($eligible->count() <= 1),

                    Radio::make('contact_id')
                        ->label('Send to')
                        ->options($eligible->mapWithKeys(fn (Contact $contact): array => [$contact->id => $contact->contact.($contact->verified_at === null ? ' — unverified' : ' — verified')])->all())
                        ->default($eligible->first()?->id)
                        ->helperText($eligible->contains(fn (Contact $contact): bool => $contact->verified_at !== null)
                            ? 'Only verified contacts are offered, since this person has one.'
                            : 'Opening the link verifies the contact it was sent to.')
                        ->visible($eligible->count() > 1)
                        ->dehydratedWhenHidden()
                        ->required(),
                ];
            })
            ->action(function (User $record, array $data): void {
                $actor = Filament::auth()->user();
                $eligible = self::linkContacts($record);
                $contact = $eligible->firstWhere('id', $data['contact_id'] ?? $eligible->first()?->id);

                abort_unless(app(ManageableAccounts::class)->canManage($actor, $record), 403);

                if ($contact === null) {
                    Notification::make()->warning()->title('That contact cannot receive the link')->body('Choose one of the contacts offered.')->send();

                    return;
                }

                try {
                    app(AccountLinkService::class)->send($record, $contact, $actor);
                } catch (ValidationException $exception) {
                    Notification::make()->warning()->title('The link was not sent')->body((string) collect($exception->errors())->flatten()->first())->send();

                    return;
                } catch (Throwable $exception) {
                    report($exception);

                    Notification::make()->danger()->title('The link could not be sent')->send();

                    return;
                }

                Notification::make()->success()->title('Link sent to '.$contact->contact)->send();
            });
    }

    /**
     * The contacts a link may go to (R1.21).
     *
     * @return Collection<int, Contact>
     */
    private static function eligibleContacts(User $record): Collection
    {
        return app(AccountLinkService::class)->eligibleContacts($record);
    }

    /**
     * The contacts staff may send a link to: those above that are an email. A mobile number is sent no link (R1.9).
     *
     * @return Collection<int, Contact>
     */
    private static function linkContacts(User $record): Collection
    {
        return app(AccountLinkService::class)->linkContacts($record);
    }

    /**
     * B58: what the Check step of Add access lists: the access chosen, and the facility and role for staff.
     *
     * @return array<string, string>
     */
    private static function addAccessFacts(Get $get): array
    {
        if ($get('kind') === 'donor') {
            return ['Access' => '**Donor**'];
        }

        if ($get('kind') === 'app_admin') {
            return ['Access' => '**App administrator**'];
        }

        $role = $get('bsf_role');
        $role = $role instanceof BsfStaffRole ? $role : BsfStaffRole::tryFrom((string) $role);
        $facility = BsfVerified::query()->find($get('bsf_verified_id'))?->display_name ?? 'the facility';

        return [
            'Access' => '**Staff**',
            'Facility' => '**'.$facility.'**',
            'Role' => '**'.($role?->getLabel() ?? 'Staff').'**',
        ];
    }

    /** Add one access the person lacks, limited to what the actor may grant. */
    public static function addAccess(): Action
    {
        return AccountAction::make('addAccess')
            ->label('Add access')
            ->modalSubmitActionLabel('Add access')
            ->modifyWizardUsing(ConfirmStep::withoutHeader())
            ->icon(Heroicon::OutlinedPlusCircle)
            ->visible(fn (User $record): bool => app(ManageableAccounts::class)->addAccessOptions(Filament::auth()->user(), $record) !== [])
            ->modalWidth('lg')
            // Nothing can be granted right now: show why, and offer nothing to submit.
            ->modalSubmitAction(fn (Action $action, User $record): Action|bool => app(ManageableAccounts::class)->defaultAddAccess(Filament::auth()->user(), $record) === null ? false : $action)
            ->steps(function (User $record): array {
                $manageable = app(ManageableAccounts::class);
                $actor = Filament::auth()->user();
                $options = $manageable->addAccessOptions($actor, $record);
                $facilities = app(GrantableAccess::class)->facilitiesFor($actor);

                return [
                    Step::make('Access')->schema([
                        Radio::make('kind')
                            ->label('Access to add')
                            ->options(collect($options)->map(fn (array $option): string => $option['label'])->all())
                            ->descriptions(collect($options)->filter(fn (array $option): bool => ! $option['available'])->map(fn (array $option): string => (string) $option['reason'])->all())
                            ->disableOptionWhen(fn (string $value): bool => ! ($options[$value]['available'] ?? false))
                            ->default($manageable->defaultAddAccess($actor, $record))
                            ->required(),

                        Select::make('bsf_verified_id')
                            ->label('Facility')
                            ->allowHtml()
                            ->options($facilities->mapWithKeys(fn ($facility): array => [$facility->id => FacilityMark::option($facility)])->all())
                            ->default($facilities->first()?->id)
                            ->selectablePlaceholder(false)
                            ->dynamicOptions(false)
                            // Only someone who can choose between facilities is asked; a facility
                            // administrator's is their own, kept from the default.
                            ->visibleJs($facilities->count() > 1 ? '$get(\'kind\') === \'bsf_staff\'' : 'false')
                            ->markAsRequired()
                            ->required(fn (Get $get): bool => $get('kind') === 'bsf_staff'),

                        Select::make('bsf_role')
                            ->label('Role at the facility')
                            ->options(BsfStaffRole::class)
                            ->default(BsfStaffRole::Staff->value)
                            ->selectablePlaceholder(false)
                            ->visibleJs('$get(\'kind\') === \'bsf_staff\'')
                            ->markAsRequired()
                            ->required(fn (Get $get): bool => $get('kind') === 'bsf_staff'),
                    ]),
                    ConfirmStep::make(
                        fn (Get $get): array => self::addAccessFacts($get),
                    ),
                ];
            })
            ->action(function (User $record, array $data): void {
                $actor = Filament::auth()->user();
                $kind = $data['kind'];

                $access = match ($kind) {
                    'donor' => ['donor' => true],
                    'app_admin' => ['app_admin' => true],
                    default => ['bsf_staff' => ['bsf_verified_id' => $data['bsf_verified_id'], 'role' => $data['bsf_role'] instanceof BsfStaffRole ? $data['bsf_role']->value : $data['bsf_role']]],
                };

                try {
                    app(RegisterAccountAction::class)->addAccess($record, $access, $actor, self::actorRole($actor));
                } catch (ValidationException $exception) {
                    Notification::make()->warning()->title('Access not added')->body((string) collect($exception->errors())->flatten()->first())->send();

                    return;
                } catch (AuthorizationException) {
                    Notification::make()->danger()->title('You are not allowed to add that access')->send();

                    return;
                }

                $record->unsetRelations();

                Notification::make()->success()->title('Access added')->send();
            });
    }

    /**
     * R1.19: replace an unverified contact, usually a typo. It reads like the registration
     * wizard's contact step: one input that takes an email or a mobile number and says what
     * it is; a claim by another account older than 24 hours is simply replaced; a fresher one
     * shows the claim section with a Send code button, and the code boxes appear once sent.
     */
    public static function replaceContact(?int $contactId = null): Action
    {
        return self::contactAction(adding: false, contactId: $contactId);
    }

    /**
     * R1.20: give a person another contact. The same form as replacing, without the contact
     * being replaced: one input, the claim section and code check for a fresh claim, and the
     * same refusal of a contact that was once revoked from this person unless an app admin adds it.
     */
    public static function addContact(): Action
    {
        return self::contactAction(adding: true);
    }

    private static function contactAction(bool $adding, ?int $contactId = null): Action
    {
        $noun = $adding ? 'added' : 'replaced';
        $unverified = fn (User $record): Builder => $record->contacts()->whereNull('verified_at')
            ->when($contactId !== null, fn (Builder $query): Builder => $query->whereKey($contactId))->getQuery();

        return AccountAction::make($adding ? 'addContact' : 'replaceContact')
            ->label($adding ? 'Add' : 'Replace unverified')
            ->modalHeading($adding ? 'Add contact' : 'Replace unverified contact')
            ->icon($adding ? Heroicon::OutlinedPlusCircle : Heroicon::OutlinedPencilSquare)
            ->color('gray')
            // A blocked person is read-only (R2.2), so it is hidden; with no unverified contact to replace it is disabled (B92).
            ->visible(fn (User $record): bool => $record->profile?->block_status !== ProfileBlockStatus::Blocked
                && app(ManageableAccounts::class)->canManage(Filament::auth()->user(), $record))
            ->disabled(fn (User $record): bool => ! $adding && ! $unverified($record)->exists())
            ->tooltip(fn (User $record): ?string => ! $adding && ! $unverified($record)->exists() ? 'No unverified contact to replace.' : null)
            ->modalWidth('lg')
            // mountUsing replaces Filament's own mounting, which fills the form with its defaults,
            // so the form is filled here too; without it the fields start with no state at all.
            ->mountUsing(function (User $record, $livewire, Schema $schema) use ($contactId, $unverified): void {
                if ($contactId !== null) {
                    $unverified($record)->findOrFail($contactId);
                }

                $livewire->contactActionTargetId = $contactId;
                $livewire->replaceProof = null;
                $livewire->replaceEditing = false;

                $schema->fill();
            })
            // Held until a fresh claim's code has been entered and verified, as Next is in the wizard.
            ->modalSubmitAction(fn (Action $action, $livewire): Action => $action->disabled(self::replaceNeedsProof($livewire)))
            ->schema(fn (User $record, $livewire): array => self::replaceContactSchema($record, $livewire, $adding, $contactId))
            ->action(function (User $record, array $data, Action $action, $livewire) use ($adding, $noun, $contactId): void {
                $actor = Filament::auth()->user();
                $replace = app(ReplaceContactAction::class);

                try {
                    $result = $adding
                        ? $replace->add($record, (string) $data['new_contact'], $actor, self::actorRole($actor), $data['code'] ?? null, $livewire->replaceProof)
                        : $replace->handle(
                            $record,
                            $record->contacts()->findOrFail($contactId ?? $data['contact_id'] ?? $record->contacts()->whereNull('verified_at')->orderBy('id')->value('id')),
                            (string) $data['new_contact'],
                            $actor,
                            self::actorRole($actor),
                            $data['code'] ?? null,
                            $livewire->replaceProof,
                        );
                } catch (ValidationException $exception) {
                    Notification::make()->warning()->title('Contact not '.$noun)->body((string) collect($exception->errors())->flatten()->first())->send();
                    $action->halt();

                    return;
                } catch (AuthorizationException) {
                    Notification::make()->danger()->title('You are not allowed to do that')->send();

                    return;
                }

                $record->unsetRelations();
                $livewire->replaceProof = null;
                $livewire->replaceEditing = false;

                $notification = Notification::make()->success()->title('Contact '.$noun);

                if ($record->activation_pending && $result['link_sent']) {
                    $notification->body('A password reset link was sent to the new contact.');
                } elseif ($record->activation_pending && $result['by_code']) {
                    $notification->body('A mobile number is sent no link. Ask the person to use Forgot password with this number: a code is texted to them.');
                } elseif ($record->activation_pending && ! $adding) {
                    $notification->warning()->body('The link could not be sent. Use "Send password reset link".');
                }

                $notification->send();
            });
    }

    private static function replaceNeedsProof($livewire): bool
    {
        // While the input is back for editing (Use another contact) there is no claim section
        // to settle; submitting shows it again if the contact is still held, as Next does.
        if ($livewire->replaceEditing) {
            return false;
        }

        $input = $livewire->replaceInput();
        $replace = app(ReplaceContactAction::class);

        return $replace->conflictFor($input) === ContactConflictMethod::Otp && ! $replace->proofIsValid($livewire->replaceProof, $input);
    }

    /** @return array<int, mixed> */
    private static function replaceContactSchema(User $record, $livewire, bool $adding = false, ?int $contactId = null): array
    {
        $replace = app(ReplaceContactAction::class);
        $unverified = fn () => $record->contacts()->whereNull('verified_at')->orderBy('id');
        $claimSection = fn (Get $get): bool => ! $livewire->replaceEditing && $replace->conflictFor((string) $get('new_contact')) === ContactConflictMethod::Otp;

        // The first two fields choose and name the contact being replaced; adding has none.
        $fields = [
            Select::make('contact_id')
                ->label('Contact to replace')
                ->options(fn (): array => $unverified()->pluck('contact', 'id')->all())
                ->default(fn (): ?int => $unverified()->value('id'))
                ->selectablePlaceholder(false)
                ->dynamicOptions(false)
                ->required()
                // With a single unverified contact there is nothing to choose; it is still sent.
                ->visible(fn (): bool => ! $adding && $unverified()->count() > 1)
                ->dehydratedWhenHidden(),

            Text::make(fn (): string => 'Replacing '.$unverified()->value('contact').'.')
                ->visible(fn (): bool => ! $adding && $unverified()->count() === 1),

            // Replaced by the claim section while a fresh claim holds the contact, so it cannot be
            // edited after a code was sent or verified; "Use another contact" brings it back.
            ViewField::make('new_contact')
                ->view('filament.forms.contact-input')
                ->viewData(fn (Get $get): array => ['hint' => $replace->availabilityHint((string) $get('new_contact')), 'submitOnEnter' => true])
                ->visible(fn (Get $get): bool => ! $claimSection($get))
                // Hidden, it still has its value: the contact is what gets claimed.
                ->dehydratedWhenHidden()
                ->required()
                ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($replace, $livewire, $record): void {
                    // Submit was pressed: show the claim section again if the contact is still held.
                    $livewire->replaceEditing = false;

                    if (! is_string($value) || trim($value) === '') {
                        return;
                    }

                    if (ContactNormalizer::parse($value) === null) {
                        $fail('Enter a valid email address or Philippine mobile number (e.g. +63 912 345 6789).');

                        return;
                    }

                    // Staff may add any other contact, but not one that was revoked from this person.
                    $parsed = ContactNormalizer::parse($value);

                    if ($parsed !== null && RevokedContacts::wasRevokedFrom($parsed['value'], $record) && ! app(ManageableAccounts::class)->canRevokeContact(Filament::auth()->user())) {
                        $fail(RevokedContacts::message());

                        return;
                    }

                    if (str_starts_with((string) $replace->availabilityHint($value), 'Blocked')) {
                        $fail('That contact is verified to another account, so it cannot be claimed.');

                        return;
                    }

                    if ($replace->conflictFor($value) === ContactConflictMethod::Otp && ! $replace->proofIsValid($livewire->replaceProof, $value)) {
                        $fail('Another account claimed this contact less than 24 hours ago. Send a code to the contact and enter it below.');
                    }
                }),

            Section::make('Contact claim conflict')
                ->visible($claimSection)
                ->footerActions([self::useAnotherContactAction()->label($contactId === null ? 'Use another contact' : 'Change new contact')])
                ->schema([
                    Text::make(fn (Get $get): string => 'Contact: '.(ContactNormalizer::parse((string) $get('new_contact'))['display'] ?? (string) $get('new_contact')))
                        ->weight('medium'),

                    Text::make('Code verified. The earlier claim on this contact is released when you '.($adding ? 'add' : 'replace').' the contact.')
                        ->visible(fn (Get $get): bool => $replace->proofIsValid($livewire->replaceProof, (string) $get('new_contact'))),

                    // The Send button with a countdown to when a new code can be sent.
                    View::make('filament.forms.code-send')
                        ->viewData(fn (Get $get): array => [
                            'expiresAt' => $replace->liveCodeExpiry((string) $get('new_contact')),
                            'proven' => $replace->proofIsValid($livewire->replaceProof, (string) $get('new_contact')),
                            'method' => 'sendReplaceCode',
                            'idleMessage' => 'Another account claimed this contact less than 24 hours ago. Send a code to the contact and enter it here.',
                        ]),
                    CodeInput::make('code')
                        ->callOnComplete('verifyReplaceCode')
                        ->label('Code sent to the contact')
                        ->helperText('Enter what the person reads from their own phone or inbox.')
                        ->required(false)
                        ->rule('nullable')
                        // Nothing to enter until a code has been sent, and nothing once it is verified.
                        ->visible(fn (Get $get): bool => $replace->liveCodeExpiry((string) $get('new_contact')) !== null
                            && ! $replace->proofIsValid($livewire->replaceProof, (string) $get('new_contact'))),
                ]),
        ];

        if ($adding) {
            return array_slice($fields, 2);
        }

        if ($contactId !== null) {
            return [
                TextEntry::make('current_contact')
                    ->label('Contact to replace')
                    ->state(fn (): ?string => $record->contacts()->whereKey($contactId)->value('contact')),
                ...array_slice($fields, 2),
            ];
        }

        return $fields;
    }

    private static function useAnotherContactAction(): Action
    {
        return Action::make('useAnotherReplaceContact')
            ->label('Use another contact')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->action(function ($livewire): void {
                // Brings the contact input back, prefilled, in place of the claim section.
                $livewire->replaceProof = null;
                $livewire->replaceEditing = true;
            });
    }

    /**
     * R1.22: verify a person's own unverified contact with a code sent to it, which the person reads
     * out. The submit stays disabled until the code is verified, as in the replace form.
     */
    public static function verifyContact(?int $contactId = null): Action
    {
        $unverified = fn (User $record): Builder => $record->contacts()->whereNull('verified_at')
            ->when($contactId !== null, fn (Builder $query): Builder => $query->whereKey($contactId))->getQuery();

        return AccountAction::make('verifyContact')
            ->label('Verify')
            ->modalHeading('Verify contact')
            ->modalSubmitActionLabel('Mark verified')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color('gray')
            ->visible(fn (User $record): bool => $record->profile?->block_status !== ProfileBlockStatus::Blocked
                && app(ManageableAccounts::class)->canManage(Filament::auth()->user(), $record))
            ->disabled(fn (User $record): bool => ! $unverified($record)->exists())
            ->tooltip(fn (User $record): ?string => $unverified($record)->exists() ? null : 'No unverified contact to verify.')
            ->modalWidth('lg')
            ->mountUsing(function (User $record, $livewire, Schema $schema) use ($contactId, $unverified): void {
                if ($contactId !== null) {
                    $unverified($record)->findOrFail($contactId);
                }

                $livewire->contactActionTargetId = $contactId;
                $livewire->verifyProof = null;
                $livewire->verifyStep = 1;

                $schema->fill();
            })
            ->modalSubmitAction(fn (Action $action, $livewire): Action => $action->disabled(! app(VerifyContactAction::class)->proofIsValid($livewire->verifyProof, $livewire->verifyTarget())))
            ->schema(function (User $record, $livewire) use ($contactId): array {
                $verify = app(VerifyContactAction::class);
                $unverified = fn () => $record->contacts()->whereNull('verified_at')->orderBy('id');

                // Step 1 picks the contact and sends the code; step 2 names it and takes the code,
                // with "Use another contact" back to step 1 (as in the replace form).
                $locked = fn (): bool => $livewire->verifyStep === 2;

                $fields = [
                    Select::make('contact_id')
                        ->label('Contact to verify')
                        ->options(fn (): array => $unverified()->pluck('contact', 'id')->all())
                        ->default(fn (): ?int => $unverified()->value('id'))
                        ->selectablePlaceholder(false)
                        ->dynamicOptions(false)
                        ->required()
                        ->visible(fn (): bool => $unverified()->count() > 1 && ! $locked())
                        ->dehydratedWhenHidden(),

                    Text::make(fn (): string => 'Verifying '.$unverified()->value('contact').'.')
                        ->visible(fn (): bool => $unverified()->count() === 1 && ! $locked()),

                    View::make('filament.forms.code-start')
                        ->visible(fn (): bool => ! $locked()),

                    Section::make('Contact being verified')
                        ->visible($locked)
                        ->footerActions($contactId === null ? [self::useAnotherVerifyContactAction($unverified)] : [])
                        ->schema([
                            Text::make(fn (): string => 'Contact: '.$livewire->verifyTarget()?->contact)
                                ->weight('medium'),

                            Text::make('Code verified. Mark the contact verified to finish.')
                                ->visible(fn (): bool => $verify->proofIsValid($livewire->verifyProof, $livewire->verifyTarget())),

                            View::make('filament.forms.code-send')
                                ->viewData(fn (): array => [
                                    'expiresAt' => $verify->liveCodeExpiry($livewire->verifyTarget()),
                                    'proven' => $verify->proofIsValid($livewire->verifyProof, $livewire->verifyTarget()),
                                    'method' => 'resendVerifyCode',
                                    'idleMessage' => 'The code has expired. Send a new one, then enter what the person reads from their own phone or inbox.',
                                ]),

                            CodeInput::make('code')
                                ->callOnComplete('checkVerifyCode')
                                ->label('Code sent to the contact')
                                ->helperText('Enter what the person reads from their own phone or inbox.')
                                ->required(false)
                                ->rule('nullable')
                                ->visible(fn (): bool => $verify->liveCodeExpiry($livewire->verifyTarget()) !== null
                                    && ! $verify->proofIsValid($livewire->verifyProof, $livewire->verifyTarget())),
                        ]),
                ];

                return $contactId === null ? $fields : [
                    TextEntry::make('verification_contact')
                        ->label('Contact to verify')
                        ->state(fn (): ?string => $livewire->verifyTarget()?->contact),
                    ...array_slice($fields, 2),
                ];
            })
            ->action(function (User $record, array $data, Action $action, $livewire): void {
                $actor = Filament::auth()->user();
                $contact = $livewire->verifyTarget();

                try {
                    abort_if($contact === null, 404);
                    app(VerifyContactAction::class)->handle($record, $contact, $actor, self::actorRole($actor), $data['code'] ?? null, $livewire->verifyProof);
                } catch (ValidationException $exception) {
                    Notification::make()->warning()->title('Contact not verified')->body((string) collect($exception->errors())->flatten()->first())->send();
                    $action->halt();

                    return;
                } catch (AuthorizationException) {
                    Notification::make()->danger()->title('You are not allowed to do that')->send();

                    return;
                }

                $record->unsetRelations();
                $livewire->verifyProof = null;

                Notification::make()->success()->title('Contact verified')->send();
            });
    }

    /** Back to the picker, only offered when there is more than one unverified contact (R1.22). */
    private static function useAnotherVerifyContactAction(Closure $unverified): Action
    {
        return Action::make('useAnotherVerifyContact')
            ->label('Use another contact')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->visible(fn (): bool => $unverified()->count() > 1)
            ->action(function ($livewire): void {
                $livewire->verifyStep = 1;
            });
    }

    /**
     * R1.12: revoke a contact, verified or not, app admin only. No replacement is asked for; one is
     * added afterwards. The reasons offered follow the contact picked, switched in the browser.
     */
    public static function revokeContact(?int $contactId = null): Action
    {
        return AccountAction::make('revokeContact')
            ->label('Revoke')
            ->modalHeading('Revoke contact')
            ->modalSubmitActionLabel('Revoke contact')
            ->icon(Heroicon::OutlinedUserMinus)
            ->color('warning')
            ->visible(fn (User $record): bool => app(ManageableAccounts::class)->canRevokeContact(Filament::auth()->user())
                && ! app(ManageableAccounts::class)->isBlocked($record))
            ->disabled(fn (User $record): bool => ! $record->contacts()->when($contactId !== null, fn (Builder $query): Builder => $query->whereKey($contactId))->exists())
            ->tooltip(fn (User $record): ?string => $record->contacts()->when($contactId !== null, fn (Builder $query): Builder => $query->whereKey($contactId))->exists() ? null : 'No contact to revoke.')
            ->modalWidth('lg')
            ->modalDescription(function (User $record) use ($contactId): string {
                if ($contactId === null) {
                    return 'The contact is freed to be claimed again. If it was verified, the person is notified. Revoking the last verified contact prevents sign-in until another contact is verified.';
                }

                if (
                    $record->contacts()->whereKey($contactId)->whereNotNull('verified_at')->exists()
                    && $record->contacts()->whereNotNull('verified_at')->count() === 1
                ) {
                    return 'This is the person’s last verified contact. Revoking it prevents sign-in until another contact is verified. The person will be notified.';
                }

                return 'The contact is freed to be claimed again. If it was verified, the person is notified.';
            })
            ->schema(function (User $record) use ($contactId): array {
                if ($contactId !== null) {
                    $contact = $record->contacts()->findOrFail($contactId);

                    return [
                        TextEntry::make('revoked_contact')
                            ->label('Contact to revoke')
                            ->state($contact->contact),
                        Select::make('reason')
                            ->label('Reason')
                            ->options($contact->verified_at !== null
                                ? ['recycled' => 'Recycled', 'dispute' => 'Dispute']
                                : ['mistake' => 'Entered by mistake', 'dispute' => 'Dispute'])
                            ->required(),
                    ];
                }

                $contacts = $record->contacts()->orderBy('id')->get();
                $verifiedIds = $contacts->whereNotNull('verified_at')->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
                $isVerified = Js::from($verifiedIds).'.includes(Number($get(\'contact_id\')))';

                return [
                    Select::make('contact_id')
                        ->label('Contact to revoke')
                        ->options($contacts->mapWithKeys(fn (Contact $contact): array => [$contact->id => $contact->contact.($contact->verified_at === null ? ' — unverified' : ' — verified')])->all())
                        ->default($contacts->first()?->id)
                        ->selectablePlaceholder(false)
                        ->dynamicOptions(false)
                        ->required(),

                    Select::make('reason_verified')
                        ->label('Reason')
                        ->options(['recycled' => 'Recycled', 'dispute' => 'Dispute'])
                        ->visibleJs($isVerified)
                        ->markAsRequired()
                        ->required(fn (Get $get): bool => in_array((int) $get('contact_id'), $verifiedIds, true)),

                    Select::make('reason_unverified')
                        ->label('Reason')
                        ->options(['mistake' => 'Entered by mistake', 'dispute' => 'Dispute'])
                        ->visibleJs('! '.$isVerified)
                        ->markAsRequired()
                        ->required(fn (Get $get): bool => ! in_array((int) $get('contact_id'), $verifiedIds, true)),
                ];
            })
            ->action(function (User $record, array $data) use ($contactId): void {
                abort_unless(app(ManageableAccounts::class)->canRevokeContact(Filament::auth()->user()), 403);

                $contact = $record->contacts()->whereKey($contactId ?? $data['contact_id'])->firstOrFail();
                $reason = $contactId !== null ? ($data['reason'] ?? '') : ($contact->verified_at !== null ? ($data['reason_verified'] ?? '') : ($data['reason_unverified'] ?? ''));

                self::run(fn () => app(ReleaseContactAction::class)->handle(contact: $contact, reason: (string) $reason, actor: Filament::auth()->user()), $record, 'Contact revoked');
            });
    }

    /**
     * R1.18: correct the person's identity details. The identity rules and the
     * version check live in UpdateProfileAction; this is only the form.
     */
    public static function editProfile(): Action
    {
        return Action::make('editProfile')
            ->label('Edit profile')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->visible(fn (Profile $record): bool => app(ManageableAccounts::class)->canEditProfile(Filament::auth()->user(), $record))
            ->modalWidth('2xl')
            // Held while an address list is loading (Alpine store, set by address-cascade.js), as the wizard's Next is.
            ->modalSubmitAction(fn (Action $action): Action => $action->extraAttributes(['x-bind:disabled' => '$store.location?.loading']))
            ->fillForm(fn (Profile $record): array => [
                'last_name' => $record->last_name,
                'first_name' => $record->first_name,
                'middle_name' => $record->middle_name,
                'suffix' => $record->suffix,
                'sex' => $record->sex instanceof \BackedEnum ? $record->sex->value : $record->sex,
                'birthdate' => Carbon::parse($record->birthdate)->toDateString(),
                'location' => [
                    'province' => $record->barangay?->cityMunicipality?->province?->name,
                    'city' => $record->barangay?->cityMunicipality?->name,
                    'barangay' => $record->barangay?->name,
                ],
                'version' => $record->version,
            ])
            ->schema([
                Hidden::make('version'),

                Grid::make(['default' => 1, 'md' => 2])->schema([
                    PersonNameInput::make('last_name')->required()->maxLength(100),
                    PersonNameInput::make('first_name')->required()->maxLength(100),
                    PersonNameInput::make('middle_name')->maxLength(100)->placeholder('DELA CRUZ')->helperText('The full middle name, not an initial.'),
                    TextInput::make('suffix')
                        ->placeholder('Jr., III, etc.')
                        ->rules([new GenerationalSuffix])
                        ->extraInputAttributes([
                            'x-on:blur' => 'const normalized = window.AimaNameSuffix.normalize($el.value); if (normalized !== $el.value) { $el.value = normalized; $el.dispatchEvent(new Event(\'input\')) }',
                        ]),
                    Select::make('sex')->options(['MALE' => 'Male', 'FEMALE' => 'Female'])->selectablePlaceholder(false)->required(),
                    DatePicker::make('birthdate')->native(false)->closeOnDateSelection()->displayFormat('j M Y')->format('Y-m-d')->maxDate(fn () => DonorAge::latestBirthdate())->required(),

                    // The same province, city/municipality and barangay dropdowns as the registration wizard.
                    ViewField::make('location')
                        ->view('filament.forms.address-cascade')
                        ->viewData(function (Profile $record): array {
                            $province = (string) ($record->barangay?->cityMunicipality?->province?->name ?? 'Leyte');

                            return [
                                'provinces' => BarangayReference::provinces(),
                                'seed' => in_array($province, BarangayReference::provinces(), true) ? [$province => BarangayReference::provinceTree($province)] : [],
                            ];
                        })
                        ->columnSpanFull()
                        ->required()
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            $place = is_array($value) ? $value : [];

                            if (BarangayReference::find((string) ($place['province'] ?? ''), (string) ($place['city'] ?? ''), (string) ($place['barangay'] ?? '')) === null) {
                                $fail('Choose a valid province, city/municipality and barangay.');
                            }
                        }),
                ]),
            ])
            ->action(function (Profile $record, array $data): void {
                $actor = Filament::auth()->user();

                // R2.8: only places in use are stored, so the chosen barangay is registered now.
                $data['barangay_id'] = BarangayReference::resolve((string) $data['location']['province'], (string) $data['location']['city'], (string) $data['location']['barangay'])->id;

                try {
                    app(UpdateProfileAction::class)->handle($record, $data, $actor, (int) $data['version'], self::actorRole($actor));
                } catch (ValidationException $exception) {
                    Notification::make()->warning()->title('Profile not updated')->body((string) collect($exception->errors())->flatten()->first())->send();

                    return;
                } catch (AuthorizationException) {
                    Notification::make()->danger()->title('You are not allowed to edit this profile')->send();

                    return;
                }

                $record->unsetRelations();

                Notification::make()->success()->title('Profile updated')->send();
            });
    }

    /** R2.2: block a profile, which suspends every account linked to it. See ManageableAccounts::canBlockProfile(). */
    public static function blockProfile(): Action
    {
        return Action::make('blockProfile')
            ->label('Block profile')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Block this profile?')
            // Staff and administrators are not notified when a block ends an attempt, so the modal says so (B25).
            ->modalDescription(fn (Profile $record): string => 'Blocking suspends every account linked to this profile.'
                .(self::hasOpenAttempt($record) ? ' Their donation attempt in progress is cancelled.' : '')
                .' The profile can be unblocked later.')
            ->modalSubmitActionLabel('Block profile')
            ->visible(fn (Profile $record): bool => $record->block_status === ProfileBlockStatus::Active
                && app(ManageableAccounts::class)->canBlockProfile(Filament::auth()->user(), $record))
            ->action(function (Profile $record): void {
                $actor = Filament::auth()->user();

                abort_unless(app(ManageableAccounts::class)->canBlockProfile($actor, $record), 403);

                self::run(fn () => app(BlockProfileAction::class)->handle($record, $actor, self::actorRole($actor)), $record, 'Profile blocked');
            });
    }

    /** Whether the person has a donation attempt in progress, at any facility (blocking ends it, R2.2). */
    private static function hasOpenAttempt(Profile $profile): bool
    {
        return DonationAttempt::query()
            ->withoutGlobalScopes()
            ->whereIn('status', DonationAttemptStatus::openValues())
            ->whereHas('donor', fn (Builder $donor): Builder => $donor->where('profile_id', $profile->getKey()))
            ->exists();
    }

    /** R2.2, R2.3: unblock a profile on re-consent. Accounts stay suspended until reactivated. Same reach as blocking. */
    public static function unblockProfile(): Action
    {
        return Action::make('unblockProfile')
            ->label('Unblock profile')
            ->icon(Heroicon::OutlinedLockOpen)
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Unblock this profile?')
            ->modalDescription('Processing of this person\'s details resumes. If they have an account, they are told, and each of their accesses stays suspended until someone reactivates it.')
            ->modalSubmitActionLabel('Unblock profile')
            ->visible(fn (Profile $record): bool => $record->block_status === ProfileBlockStatus::Blocked
                && app(ManageableAccounts::class)->canLiftBlock(Filament::auth()->user(), $record))
            ->action(function (Profile $record): void {
                $actor = Filament::auth()->user();

                abort_unless(app(ManageableAccounts::class)->canLiftBlock($actor, $record), 403);

                self::run(fn () => app(UnblockProfileAction::class)->handle(profile: $record, reason: 're_consent', actor: $actor, actorRole: self::actorRole($actor)), $record, 'Profile unblocked');
            });
    }

    /** Start the account wizard for a person who has none, with them already chosen. */
    public static function registerAccount(string $page): Action
    {
        return Action::make('registerAccount')
            ->label('Register account')
            ->icon(Heroicon::OutlinedUserPlus)
            ->visible(fn (Profile $record): bool => $record->user === null
                && $record->block_status === ProfileBlockStatus::Active
                && $page::canAccess())
            ->url(fn (Profile $record): string => $page::getUrl(['profile' => $record->getKey()]));
    }

    public static function suspendAdminAccess(): Action
    {
        return self::stateAction('suspendAdminAccess', 'Suspend', Heroicon::OutlinedPauseCircle, 'gray')
            ->visible(fn (User $record): bool => $record->appAdminAccount !== null
                && ! $record->appAdminAccount->suspended
                && Gate::forUser(Filament::auth()->user())->allows('update', $record->appAdminAccount))
            ->disabled(fn (User $record): bool => self::adminSuspendBlocked($record) !== null)
            ->tooltip(fn (User $record): ?string => self::adminSuspendBlocked($record))
            ->action(function (User $record, array $data): void {
                self::run(fn () => app(ChangeAppAdminAccountStateAction::class)->suspend($record->appAdminAccount, Filament::auth()->user(), $data['reason'] ?? null), $record, 'App administrator access suspended');
            });
    }

    public static function reactivateAdminAccess(): Action
    {
        return self::stateAction('reactivateAdminAccess', 'Reactivate', Heroicon::OutlinedArrowPath, 'success')
            ->visible(fn (User $record): bool => $record->appAdminAccount?->suspended === true
                && Gate::forUser(Filament::auth()->user())->allows('reactivate', $record->appAdminAccount))
            ->action(function (User $record, array $data): void {
                self::run(fn () => app(ChangeAppAdminAccountStateAction::class)->reactivate($record->appAdminAccount, Filament::auth()->user(), $data['reason'] ?? null), $record, 'App administrator access reactivated');
            });
    }

    public static function suspendStaffAccess(): Action
    {
        return self::stateAction('suspendStaffAccess', 'Suspend', Heroicon::OutlinedPauseCircle, 'gray')
            ->visible(fn (User $record): bool => $record->bsfStaffAccount !== null
                && ! $record->bsfStaffAccount->suspended
                && Gate::forUser(Filament::auth()->user())->allows('update', $record->bsfStaffAccount))
            ->disabled(fn (User $record): bool => self::staffSuspendBlocked($record) !== null)
            ->tooltip(fn (User $record): ?string => self::staffSuspendBlocked($record))
            ->modalDescription(fn (User $record): ?string => self::isOnlyActiveAdministrator($record) ? self::noAdministratorWarning() : null)
            ->action(function (User $record, array $data): void {
                self::run(fn () => app(ChangeBsfStaffAccountStateAction::class)->suspend($record->bsfStaffAccount, Filament::auth()->user(), $data['reason'] ?? null), $record, 'Staff access suspended');
            });
    }

    public static function reactivateStaffAccess(): Action
    {
        return self::stateAction('reactivateStaffAccess', 'Reactivate', Heroicon::OutlinedArrowPath, 'gray')
            ->visible(fn (User $record): bool => $record->bsfStaffAccount?->suspended === true
                && Gate::forUser(Filament::auth()->user())->allows('reactivate', $record->bsfStaffAccount))
            ->action(function (User $record, array $data): void {
                self::run(fn () => app(ChangeBsfStaffAccountStateAction::class)->reactivate($record->bsfStaffAccount, Filament::auth()->user(), $data['reason'] ?? null), $record, 'Staff access reactivated');
            });
    }

    /**
     * R1.18: change the role of a BSF staff access, and, for an app admin only, the facility it is
     * at. A BSF administrator keeps to the role.
     */
    public static function changeStaffRole(): Action
    {
        $canMove = fn (User $record): bool => $record->bsfStaffAccount !== null
            && Gate::forUser(Filament::auth()->user())->allows('changeFacility', $record->bsfStaffAccount);

        return AccountAction::make('changeStaffRole')
            ->label(fn (User $record): string => $canMove($record) ? 'Change facility or role' : 'Change role')
            ->button()
            ->hiddenLabel()
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->modalHeading(fn (User $record): string => $canMove($record) ? 'Change facility or role' : 'Change role')
            ->color('gray')
            ->visible(fn (User $record): bool => $record->bsfStaffAccount !== null
                && Gate::forUser(Filament::auth()->user())->allows('update', $record->bsfStaffAccount))
            // Shown but disabled on one's own access, as Suspend is: hiding it leaves people wondering where it went.
            ->disabled(fn (User $record): bool => ! Gate::forUser(Filament::auth()->user())->allows('changeRole', $record->bsfStaffAccount))
            ->tooltip(fn (User $record): ?string => Gate::forUser(Filament::auth()->user())->allows('changeRole', $record->bsfStaffAccount) ? null : 'You cannot change your own role.')
            ->schema(function (User $record) use ($canMove): array {
                $facilities = app(GrantableAccess::class)->facilitiesFor(Filament::auth()->user());
                $current = $record->bsfStaffAccount?->bsfVerified;

                return [
                    Text::make(self::noAdministratorWarning())
                        ->color('warning')
                        ->visible(fn (): bool => self::isOnlyActiveAdministrator($record)),

                    Select::make('bsf_verified_id')
                        ->label('Facility')
                        // The active facilities, and the one they are at now even if it is no longer active.
                        ->allowHtml()
                        ->options($facilities->push(...array_filter([$current]))->unique('id')->mapWithKeys(fn ($facility): array => [$facility->id => FacilityMark::option($facility)])->all())
                        ->default(fn (): ?int => $record->bsfStaffAccount?->bsf_verified_id)
                        ->selectablePlaceholder(false)
                        ->dynamicOptions(false)
                        ->required()
                        ->visible(fn (): bool => $canMove($record))
                        ->dehydratedWhenHidden(false),

                    Select::make('role')
                        ->label('Role at the facility')
                        ->options(BsfStaffRole::class)
                        ->default(fn (): ?string => $record->bsfStaffAccount?->role)
                        ->selectablePlaceholder(false)
                        ->required(),
                ];
            })
            ->action(function (User $record, array $data) use ($canMove): void {
                $actor = Filament::auth()->user();
                $role = $data['role'] instanceof BsfStaffRole ? $data['role']->value : (string) $data['role'];
                $account = $record->bsfStaffAccount;

                self::run(fn () => DB::transaction(function () use ($account, $data, $role, $actor, $canMove, $record): void {
                    $change = app(ChangeBsfStaffAccountStateAction::class);

                    // The facility first: a role change is then judged against the facility they are at.
                    if (isset($data['bsf_verified_id']) && $canMove($record)) {
                        $change->changeFacility($account, (int) $data['bsf_verified_id'], $actor);
                    }

                    $change->changeRole($account->fresh(), $role, $actor);
                }), $record, 'Staff access changed');
            });
    }

    /** Suspend a donor access. A reason is required for donors (R1.18). */
    public static function suspendDonorAccess(): Action
    {
        return self::stateAction('suspendDonorAccess', 'Suspend', Heroicon::OutlinedPauseCircle, 'gray', reasonRequired: true)
            ->visible(fn (User $record): bool => self::donorStatus($record) === DonorAccountStatus::Active
                && app(ManageableAccounts::class)->canManageDonorAccess(Filament::auth()->user(), $record))
            ->action(function (User $record, array $data): void {
                self::run(fn () => app(UpdateDonorAccountStatusAction::class)->handle($record->donorAccount, DonorAccountStatus::Suspended, null, $data['reason'], Filament::auth()->user(), self::actorRole(Filament::auth()->user())), $record, 'Donor access suspended');
            });
    }

    /**
     * Reactivate a donor access that was suspended, or that the donor deactivated
     * themselves (the fallback to reactivating by signing in, R2.1). A reason is required.
     */
    public static function reactivateDonorAccess(): Action
    {
        return self::stateAction('reactivateDonorAccess', 'Reactivate', Heroicon::OutlinedArrowPath, 'success', reasonRequired: true)
            ->modalDescription(fn (User $record): ?string => self::donorStatus($record) === DonorAccountStatus::Deactivated
                ? 'The donor deactivated this account themselves. They are notified when it is reactivated.'
                : null)
            ->visible(fn (User $record): bool => in_array(self::donorStatus($record), [DonorAccountStatus::Suspended, DonorAccountStatus::Deactivated], true)
                && app(ManageableAccounts::class)->canManageDonorAccess(Filament::auth()->user(), $record))
            ->action(function (User $record, array $data): void {
                self::run(fn () => app(UpdateDonorAccountStatusAction::class)->handle($record->donorAccount, DonorAccountStatus::Active, null, $data['reason'], Filament::auth()->user(), self::actorRole(Filament::auth()->user())), $record, 'Donor access reactivated');
            });
    }

    /** Why the app admin access cannot be suspended right now, or null when it can. */
    private static function adminSuspendBlocked(User $record): ?string
    {
        $actor = Filament::auth()->user();
        $account = $record->appAdminAccount;

        if (Gate::forUser($actor)->allows('suspend', $account)) {
            return null;
        }

        return (int) $account->user_id === (int) $actor->id
            ? 'You cannot suspend your own access.'
            : 'This is the last active App Administrator. Another App Administrator must be active first.';
    }

    /** Whether this is the facility's only active administrator, so suspending, demoting or moving them leaves it with none. */
    private static function isOnlyActiveAdministrator(User $record): bool
    {
        $account = $record->bsfStaffAccount;

        return $account !== null
            && ! $account->suspended
            && $account->role === BsfStaffRole::Administrator->value
            && ! BsfStaffAccount::query()
                ->forFacility($account->bsf_verified_id)
                ->where('id', '!=', $account->id)
                ->where('role', BsfStaffRole::Administrator->value)
                ->where('suspended', false)
                ->exists();
    }

    private static function noAdministratorWarning(): string
    {
        return 'This is the facility\'s only active administrator. It will have none until another is added.';
    }

    /** Why the staff access cannot be suspended right now, or null when it can. */
    private static function staffSuspendBlocked(User $record): ?string
    {
        $actor = Filament::auth()->user();
        $account = $record->bsfStaffAccount;

        if (Gate::forUser($actor)->allows('suspend', $account)) {
            return null;
        }

        return 'You cannot suspend your own access.';
    }

    private static function stateAction(string $name, string $label, Heroicon $icon, string $color, bool $reasonRequired = false): Action
    {
        return AccountAction::make($name)
            ->label($label)
            ->button()
            ->icon($icon)
            ->color($color)
            ->modalHeading($label.' access')
            ->schema([
                Textarea::make('reason')
                    ->label('Reason')
                    ->rows(2)
                    ->maxLength(500)
                    ->required($reasonRequired),
            ]);
    }

    private static function donorStatus(User $record): ?DonorAccountStatus
    {
        $status = $record->donorAccount?->active_status;

        return $status instanceof DonorAccountStatus ? $status : DonorAccountStatus::tryFrom((string) $status);
    }

    private static function run(callable $change, User|Profile $record, string $success): void
    {
        try {
            $change();
        } catch (ValidationException $exception) {
            Notification::make()->warning()->title('Not changed')->body((string) collect($exception->errors())->flatten()->first())->send();

            return;
        } catch (AuthorizationException) {
            Notification::make()->danger()->title('You are not allowed to do that')->send();

            return;
        }

        $record->unsetRelations();

        Notification::make()->success()->title($success)->send();
    }

    private static function actorRole(User $actor): string
    {
        return app(GrantableAccess::class)->isActiveAppAdmin($actor)
            ? AccountRole::AppAdministrator->value
            : ActorRole::forFacilityStaff($actor->bsfStaffAccount)->value;
    }
}
