<?php

namespace App\Filament\Concerns;

use App\Actions\ReplaceContactAction;
use App\Actions\VerifyContactAction;
use App\Models\Contact;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * R1.18 to R1.22: the details page of an account, shared by the admin panel and the facility
 * panel. The contact forms (replace, add, verify) keep their working state here: the proofs
 * of a code that was checked, which step the form is on, and the Livewire methods the code
 * boxes and Send buttons call. A page using this must show one User record.
 */
trait ManagesAccountPage
{
    #[Locked]
    public ?int $contactActionTargetId = null;

    /**
     * R1.19: the code typed for a fresh claim, checked as soon as it is complete. Held in this
     * page's state only, never stored; Locked so the browser cannot set it.
     *
     * @var array{contact?: string, claimant?: int, claimed_at?: string, verified_at?: string}|null
     */
    #[Locked]
    public ?array $replaceProof = null;

    /**
     * R1.19: while a fresh claim holds the new contact, the input is replaced by the claim
     * section; "Use another contact" brings it back, prefilled. Pure UI state.
     */
    public bool $replaceEditing = false;

    /** The typed contact of the open Replace contact form. */
    public function replaceInput(): string
    {
        return (string) ($this->mountedActions[0]['data']['new_contact'] ?? '');
    }

    /** Send the code to the typed contact (R1.19). Called by the Send button in the claim section. */
    public function sendReplaceCode(): void
    {
        try {
            app(ReplaceContactAction::class)->sendCode($this->replaceInput(), Filament::auth()->user());
        } catch (ValidationException $exception) {
            Notification::make()->warning()->title('Code not sent')->body((string) collect($exception->errors())->flatten()->first())->send();

            return;
        }

        Notification::make()->success()->title('Code sent to the contact')->send();
    }

    /**
     * Called by the code boxes when the six digits are complete: checks the code now so a
     * correct one enables the submit, and a wrong or expired one shows why.
     */
    public function verifyReplaceCode(): void
    {
        $this->resetErrorBag('mountedActions.0.data.code');
        $this->replaceProof = null;

        try {
            $this->replaceProof = app(ReplaceContactAction::class)->checkCode($this->replaceInput(), (string) ($this->mountedActions[0]['data']['code'] ?? ''));
        } catch (ValidationException $exception) {
            $this->addError('mountedActions.0.data.code', (string) collect($exception->errors())->flatten()->first());
        }
    }

    /**
     * R1.22: the code typed for the contact being verified, checked as soon as it is complete.
     * Held in this page's state only; Locked so the browser cannot set it.
     *
     * @var array{contact_id?: int, claimed_at?: string, verified_at?: string}|null
     */
    #[Locked]
    public ?array $verifyProof = null;

    /** R1.22: 1 while a contact is being picked, 2 once its code is being entered. Pure UI state. */
    public int $verifyStep = 1;

    /** The fixed row target, or the contact picked in the donor detail page's account-wide form. */
    public function verifyTarget(): ?Contact
    {
        $unverified = $this->getRecord()->user->contacts()->whereNull('verified_at')->orderBy('id');
        $id = $this->contactActionTargetId ?? $this->mountedActions[0]['data']['contact_id'] ?? null;

        return $id === null || $id === '' ? $unverified->first() : $unverified->whereKey($id)->first();
    }

    /**
     * Step 1 to step 2 (R1.22): send the code to the picked contact and move on to entering it.
     * A live code, or a code already verified, is not sent again; the actor just carries on.
     */
    public function sendVerifyCode(): void
    {
        $contact = $this->verifyTarget();
        $verify = app(VerifyContactAction::class);

        try {
            abort_if($contact === null, 404);

            if ($verify->proofIsValid($this->verifyProof, $contact)) {
                $this->verifyStep = 2;

                return;
            }

            if ($verify->liveCodeExpiry($contact) !== null) {
                $this->verifyStep = 2;
                Notification::make()->info()->title('A code was already sent to this contact')->body('Enter it below.')->send();

                return;
            }

            $verify->sendCode($this->getRecord()->user, $contact, Filament::auth()->user());
        } catch (ValidationException $exception) {
            Notification::make()->warning()->title('Code not sent')->body((string) collect($exception->errors())->flatten()->first())->send();

            return;
        }

        $this->verifyStep = 2;
        $this->verifyProof = null;

        Notification::make()->success()->title('Code sent to the contact')->send();
    }

    /** Resend from step 2, once the live code has expired (R1.22). */
    public function resendVerifyCode(): void
    {
        $this->sendVerifyCode();
    }

    /** Called by the code boxes once complete: a correct code enables the submit, a wrong one shows why. */
    public function checkVerifyCode(): void
    {
        $this->resetErrorBag('mountedActions.0.data.code');
        $this->verifyProof = null;

        try {
            $contact = $this->verifyTarget();
            abort_if($contact === null, 404);
            $this->verifyProof = app(VerifyContactAction::class)->checkCode($this->getRecord()->user, $contact, (string) ($this->mountedActions[0]['data']['code'] ?? ''), Filament::auth()->user());
        } catch (ValidationException $exception) {
            $this->addError('mountedActions.0.data.code', (string) collect($exception->errors())->flatten()->first());
        }
    }
}
