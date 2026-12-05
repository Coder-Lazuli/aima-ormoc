<?php

namespace App\Http\Controllers\Api;

use App\Actions\BlockProfileAction;
use App\Actions\GrantLiveTrackingConsentAction;
use App\Actions\RevokeTrustedDeviceAction;
use App\Actions\UpdateDonorAccountStatusAction;
use App\Actions\WithdrawLiveTrackingConsentAction;
use App\Enums\AccountRole;
use App\Enums\DonorAccountStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DeactivateDonorRequest;
use App\Http\Requests\Api\DonorHistoryRequest;
use App\Http\Requests\Api\StopUsingDataRequest;
use App\Http\Resources\Api\ConflictResource;
use App\Http\Resources\Api\CurrentVisitResource;
use App\Http\Resources\Api\DonationVisitResource;
use App\Http\Resources\Api\DonorEligibilityResource;
use App\Http\Resources\Api\DonorUserResource;
use App\Http\Resources\Api\HistoryYearsResource;
use App\Http\Resources\Api\LiveLocationConsentResource;
use App\Http\Resources\Api\MessageResource;
use App\Http\Resources\Api\PersonalInformationResource;
use App\Http\Resources\Api\TrustedDeviceResource;
use App\Models\User;
use App\Services\Donors\DonorPersonalInformation;
use App\Services\Donors\DonorSelfServiceRead;
use App\Services\Donors\EligibilityGuidance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class DonorProfileController extends Controller
{
    /**
     * The donor's own finished visits, ten to a page, newest first (R4.3). Filter by `outcome` and `year` as the
     * donor panel does. A facility's own log entries are not part of it (B76).
     */
    public function history(DonorHistoryRequest $request, DonorSelfServiceRead $read): AnonymousResourceCollection
    {
        return DonationVisitResource::collection($read->historyAttempts($request->user(), $request->validated()));
    }

    /**
     * The donor's own recorded details, read-only (R4.3): name, birthdate, sex and the barangay-level address. A
     * correction is made by blood-bank staff or the DPO, not here.
     */
    public function personalInformation(Request $request, DonorPersonalInformation $information): PersonalInformationResource
    {
        return new PersonalInformationResource($information->for($request->user()));
    }

    /**
     * Stop using my data (R2.11): the donor withdraws their consent. Asks the current password (wrong guesses counted
     * with the web's). Goes through the same action as the web: every access the person holds is suspended, a visit in
     * progress is cancelled, and it is audited as the donor's own. The app is signed out at once; getting back is an
     * administrator's or a blood bank's to do (R2.2, R2.3). 409 when the person is the last administrator.
     */
    public function stopUsingData(StopUsingDataRequest $request, BlockProfileAction $block): MessageResource|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $block->handle($user->profile, $user, AccountRole::Donor->value);
        } catch (ValidationException $exception) {
            return $this->conflict($exception->errors()['block_status'][0] ?? 'Your profile changed. Please refresh and try again.');
        }

        // The web signs the person out with the block; the app's sessions end here rather than on the next request.
        $user->endAppSessions();

        return new MessageResource('Your data is no longer in use, and you have been signed out.');
    }

    /**
     * The years the donor has finished visits in, newest first: what the history's year filter offers (R4.3).
     */
    public function historyYears(Request $request, DonorSelfServiceRead $read): HistoryYearsResource
    {
        return new HistoryYearsResource($read->historyYears($request->user()));
    }

    /**
     * The visit the donor has in progress, with the steps staff have recorded so far (R4.3). 204 when there is none.
     * The history never holds an open visit, so this is the only place the app gets it.
     */
    public function currentVisit(Request $request, DonorSelfServiceRead $read): CurrentVisitResource|Response
    {
        $attempt = $read->currentVisitAttempt($request->user());

        return $attempt === null ? response()->noContent() : new CurrentVisitResource($attempt);
    }

    /**
     * What the donor's Eligibility page shows (R4.3, R6.3): the state, when it clears, and any deferral with the
     * facility that recorded it. The app's home says only Eligible or Not Eligible; this is where the details are.
     */
    public function eligibility(Request $request, DonorSelfServiceRead $read, EligibilityGuidance $guidance): DonorEligibilityResource
    {
        return new DonorEligibilityResource((object) [
            ...$read->eligibilityDetails($request->user()),
            ...$guidance->for($request->user()),
        ]);
    }

    /**
     * Get donor trusted devices list (R1.13).
     */
    public function devices(Request $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        return TrustedDeviceResource::collection(
            $user->trustedDevices()->orderByDesc('last_logged_in_at')->get(),
        );
    }

    /**
     * Revoke a trusted device (R1.13), with the tokens issued to it. The device the request comes from cannot be
     * revoked here (422): the donor signs out instead.
     */
    public function revokeDevice(Request $request, string $deviceId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $device = $user->trustedDevices()->where('device_id', $deviceId)->first();
        if ($device === null) {
            throw new NotFoundHttpException('Trusted device not found.');
        }

        app(RevokeTrustedDeviceAction::class)->handle($user, $device, $request->header('X-Device-Id'));

        return response()->json([
            'message' => 'Device access revoked successfully.',
        ]);
    }

    /**
     * Toggle live location consent under R2.4.
     */
    public function toggleLiveLocation(Request $request): LiveLocationConsentResource
    {
        // Two changes (one off and one on) every two seconds per donor at most (`donor-api-location-toggle`, B144). The donor
        // panel's own actions are limited to ten a minute.
        $validated = $request->validate([
            'consented' => ['required', 'boolean'],
        ]);
        /** @var User $user */
        $user = $request->user();
        $account = $user->donorAccount;

        if ($account === null) {
            throw ValidationException::withMessages([
                'consented' => 'A donor account is required to manage live-location consent.',
            ]);
        }

        if ($validated['consented']) {
            app(GrantLiveTrackingConsentAction::class)->handle($account);
        } else {
            app(WithdrawLiveTrackingConsentAction::class)->handle($account, $user);
        }

        return new LiveLocationConsentResource((bool) $validated['consented']);
    }

    /**
     * Leave donor access (R2.1). Asks for the current password, takes the donor access version the app last read
     * (409 when it changed since), and goes through the same action as the web, so it is audited as the donor's own.
     * The session stays, so the app can show the reactivation confirmation.
     */
    public function deactivate(DeactivateDonorRequest $request): DonorUserResource|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $account = $user->donorAccount;

        if (! $account?->isActive()) {
            return $this->conflict(null);
        }

        try {
            app(UpdateDonorAccountStatusAction::class)->handle(
                $account,
                DonorAccountStatus::Deactivated,
                baseVersion: $request->filled('version') ? $request->integer('version') : null,
                actor: $user,
            );
        } catch (ValidationException $exception) {
            return $this->conflict($exception->errors()['active_status'][0] ?? null);
        }

        return new DonorUserResource($user->fresh());
    }

    /**
     * Confirm reactivating donor access (R2.1). Signing in alone never reactivates; this does. A donor already
     * active is answered as is. A blocked profile cannot reactivate itself (409), and a suspended account never
     * reaches here.
     */
    public function reactivate(Request $request): DonorUserResource|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $account = $user->donorAccount;

        if ($account?->isDeactivated()) {
            try {
                app(UpdateDonorAccountStatusAction::class)->handle($account, DonorAccountStatus::Active, actor: $user);
            } catch (ValidationException $exception) {
                return $this->conflict($exception->errors()['active_status'][0] ?? null);
            }
        }

        return new DonorUserResource($user->fresh());
    }

    /**
     * The donor access changed elsewhere since the app read it (OCC), or cannot change this way (409).
     */
    private function conflict(?string $message): JsonResponse
    {
        return (new ConflictResource($message ?? 'Your donor access changed. Refresh and try again.'))
            ->response()
            ->setStatusCode(409);
    }
}
