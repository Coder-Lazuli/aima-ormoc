<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StartNotificationBreakRequest;
use App\Http\Requests\Api\UpdateNotificationChoicesRequest;
use App\Http\Resources\Api\ConflictResource;
use App\Http\Resources\Api\NotificationChoicesResource;
use App\Models\DonorAccount;
use App\Services\Donors\DonorNotificationChoices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class NotificationChoicesController extends Controller
{
    public function __construct(private readonly DonorNotificationChoices $choices) {}

    /**
     * What the donor hears about (R6.4): the groups they can switch off, and the break if one is running. The same as
     * Account, Notifications on the web.
     */
    public function show(Request $request): NotificationChoicesResource
    {
        return $this->resource($request);
    }

    /**
     * Switch groups of operational notices on or off (R6.4). A group not named is left as it was. 409 during a break:
     * the choices are paused until it ends.
     */
    public function update(UpdateNotificationChoicesRequest $request): NotificationChoicesResource|JsonResponse
    {
        try {
            $this->choices->save($this->account($request), $request->validated('groups'));
        } catch (ValidationException $exception) {
            return $this->conflict($exception);
        }

        return $this->resource($request);
    }

    /**
     * Pause every reminder and update for a number of days, weeks or months the donor chooses, up to a year (R6.4).
     * Security notices still arrive. 422 for a number below 1, a unit that is not days, weeks or months, or a break
     * longer than a year.
     */
    public function startBreak(StartNotificationBreakRequest $request): NotificationChoicesResource
    {
        $this->choices->startBreak(
            $this->account($request),
            $request->integer('amount'),
            $request->string('unit')->toString(),
        );

        return $this->resource($request);
    }

    /**
     * End the break early (R6.4); the donor's choices apply again.
     */
    public function endBreak(Request $request): NotificationChoicesResource
    {
        $this->choices->endBreak($this->account($request));

        return $this->resource($request);
    }

    private function resource(Request $request): NotificationChoicesResource
    {
        return new NotificationChoicesResource($this->account($request), $this->choices);
    }

    private function account(Request $request): DonorAccount
    {
        return $request->user()->donorAccount ?? throw new NotFoundHttpException('No donor account.');
    }

    private function conflict(ValidationException $exception): JsonResponse
    {
        return (new ConflictResource($exception->errors()['groups'][0] ?? 'Your choices cannot be changed now.'))
            ->response()
            ->setStatusCode(409);
    }
}
