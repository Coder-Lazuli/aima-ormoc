<?php

namespace App\Http\Controllers\Api;

use App\Actions\AddOwnContactAction;
use App\Actions\ContactRemovalGuard;
use App\Actions\RemoveContactAction;
use App\Actions\SetContactNotifyAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AddContactRequest;
use App\Http\Requests\Api\SendContactCodeRequest;
use App\Http\Requests\Api\UpdateContactRequest;
use App\Http\Resources\Api\ContactCodeSentResource;
use App\Http\Resources\Api\ContactResource;
use App\Http\Resources\Api\MessageResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ContactController extends Controller
{
    /**
     * The donor's own contacts, newest first (R1.11), with whether each can be removed.
     */
    public function index(Request $request, ContactRemovalGuard $guard): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();
        $contacts = $user->contacts()->get()->sortByDesc('created_at')->values();

        $contacts->each(fn ($contact) => $contact->setAttribute('can_remove', ! $guard->leavesNoVerifiedContact($contact, $contacts)));

        return ContactResource::collection($contacts);
    }

    /**
     * Send a code to a contact to add, or to one of the donor's own that is not verified (R1.23).
     *
     * The current password is asked first. Whatever the contact, the answer is the same: a code was sent if it can be
     * added. A contact that cannot be added (another account's verified contact) is sent nothing and is not told apart.
     * Only what concerns the donor's own account is refused: a contact already theirs, one revoked from them, two of
     * that kind already held, too many codes asked for (422), a blocked profile (403).
     */
    public function sendCode(SendContactCodeRequest $request, AddOwnContactAction $add): ContactCodeSentResource
    {
        /** @var User $user */
        $user = $request->user();

        return new ContactCodeSentResource($add->sendCode($user, $request->string('contact')->toString(), $request->input('password')));
    }

    /**
     * Enter the code that was sent: the contact is then the donor's, and verified (R1.23).
     *
     * The contact is the one the code was sent for and is not sent again. A wrong, expired or spent code is a 422 on
     * `code`, and the fifth wrong guess spends it.
     */
    public function store(AddContactRequest $request, AddOwnContactAction $add, ContactRemovalGuard $guard): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $contact = $add->confirm($user, $request->string('code')->toString());
        $contact->setAttribute('can_remove', ! $guard->leavesNoVerifiedContact($contact, $user->contacts()->get()));

        return (new ContactResource($contact))->response()->setStatusCode(201);
    }

    /**
     * Turn delivery of operational notices to one of the donor's own contacts on or off (R6.1-EX3). Security notices
     * still arrive. A contact that is not theirs is a 404, the same as one that does not exist.
     */
    public function update(UpdateContactRequest $request, int $contact, SetContactNotifyAction $setNotify, ContactRemovalGuard $guard): ContactResource
    {
        /** @var User $user */
        $user = $request->user();

        $setNotify->handle($user, $user->contacts()->whereKey($contact)->firstOrFail(), $request->boolean('notify'));

        $contacts = $user->contacts()->get();
        $updated = $contacts->firstWhere('id', $contact);
        $updated->setAttribute('can_remove', ! $guard->leavesNoVerifiedContact($updated, $contacts));

        return new ContactResource($updated);
    }

    /**
     * Remove one of the donor's own contacts (R1.11). Never the last verified one (422). A contact that is not theirs
     * is a 404, the same as one that does not exist.
     */
    public function destroy(Request $request, int $contact, RemoveContactAction $remove): MessageResource
    {
        /** @var User $user */
        $user = $request->user();

        $remove->handle($user, $user->contacts()->whereKey($contact)->firstOrFail());

        return new MessageResource('Contact removed.');
    }
}
