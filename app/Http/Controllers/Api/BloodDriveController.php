<?php

namespace App\Http\Controllers\Api;

use App\Actions\MarkDriveWillingAction;
use App\Actions\WithdrawDriveWillingAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SetDriveWillingnessRequest;
use App\Http\Resources\Api\DriveResource;
use App\Models\BloodDrive;
use App\Models\User;
use App\Services\BloodDrives\DonorDriveRead;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * R5.3's donor half: browse drives and say whether you will attend. Reads through `DonorDriveRead` and writes through
 * `MarkDriveWillingAction` and `WithdrawDriveWillingAction`, the donor panel's own, so the two cannot disagree about
 * who may vote or why not.
 */
class BloodDriveController extends Controller
{
    /** More than a city has upcoming at once; the list is one call, not a pager. */
    private const LIST_LIMIT = 50;

    /**
     * The drives a donor can see, soonest first: upcoming and ongoing, never cancelled or finished. Each says whether
     * the donor is on the list and whether they can vote, and why not. A drive is viewable whatever the donor's
     * eligibility; only the vote is gated.
     */
    public function index(Request $request, DonorDriveRead $drives): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        return DriveResource::collection(
            $drives->forDonor($user, self::LIST_LIMIT, page: 1)->getCollection()
                ->map(fn (array $drive): DriveResource => new DriveResource($drive)),
        );
    }

    /**
     * One drive the donor can see. A cancelled or finished drive is not found, as it is not listed.
     */
    public function show(Request $request, int $id, DonorDriveRead $drives): DriveResource
    {
        /** @var User $user */
        $user = $request->user();

        return new DriveResource($drives->find($user, $id) ?? throw new NotFoundHttpException('Blood drive not found.'));
    }

    /**
     * Say whether you will attend (R5.3-EX14). `willing: true` marks, `willing: false` withdraws; asking for the state
     * you already have changes nothing. Marking is refused with the web's sentence when the account is not active, the
     * drive has started or is cancelled, or the donor is not eligible by the drive's date (422). Withdrawing needs no
     * eligibility and is allowed while the drive is cancelled, but not once it has started. The answer is the drive as
     * it now stands for the donor.
     */
    public function willingness(
        SetDriveWillingnessRequest $request,
        int $id,
        MarkDriveWillingAction $mark,
        WithdrawDriveWillingAction $withdraw,
        DonorDriveRead $drives,
    ): DriveResource {
        /** @var User $user */
        $user = $request->user();
        $drive = BloodDrive::query()->find($id) ?? throw new NotFoundHttpException('Blood drive not found.');

        $request->boolean('willing')
            ? $mark->handle($drive, $user)
            : $withdraw->handle($drive, $user);

        return new DriveResource($drives->viewFor($user, $drive));
    }
}
