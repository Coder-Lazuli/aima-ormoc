<?php

namespace App\Services\Donors;

use App\Enums\AccountRole;
use App\Enums\DonorNotificationGroup;
use App\Jobs\DeliverEligibilityReminderContact;
use App\Models\Donor;
use App\Models\Notification;
use App\Models\NotificationType;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class EligibilityReminderService
{
    public function __construct(
        private readonly DonorEligibility $eligibility,
        private readonly NotificationService $notifications,
    ) {}

    public function remind(int $donorId): bool
    {
        return DB::transaction(function () use ($donorId): bool {
            $donor = Donor::query()->lockForUpdate()->find($donorId);

            if ($donor === null) {
                return false;
            }

            $user = $donor->user;
            $account = $user?->donorAccount()->lockForUpdate()->first();

            if ($account === null || ! $account->isActive()
                || $account->operationalNotifBreak?->isRunning()
                || $account->mutes(DonorNotificationGroup::Eligibility)
                || ! NotificationType::query()->where('code', 'DONATION_ELIGIBLE')->where('active', true)->exists()) {
                return false;
            }

            $donation = $this->eligibility->lastDonation($donor);
            $eligibleOn = $this->eligibility->eligibleOn($donor);

            if ($donation === null || $eligibleOn === null) {
                return false;
            }

            $now = now();
            $firstDue = $eligibleOn->copy()->subDay()->setTime(17, 0);

            if ($now->lt($firstDue)) {
                return false;
            }

            $cycle = ['donor_id' => $donorId, 'donation_timeline_id' => $donation->id, 'eligible_on' => $eligibleOn->toDateString()];
            $state = DB::table('donor_eligibility_reminders')->where($cycle)->first();

            if ($state !== null) {
                $lastReceived = Notification::query()
                    ->whereHas('audience', fn (Builder $query): Builder => $query->where('user_id', $user->id))
                    ->max('created_at');
                $quietSince = Carbon::parse($state->last_sent_at);

                if ($lastReceived !== null && Carbon::parse($lastReceived)->gt($quietSince)) {
                    $quietSince = Carbon::parse($lastReceived);
                }

                if ($eligibleOn->gt($now->copy()->startOfDay()) || $now->lt($quietSince->copy()->addDays(30))) {
                    return false;
                }
            } elseif ($now->toDateString() !== $firstDue->toDateString()
                && $eligibleOn->gt($now->copy()->startOfDay())) {
                return false;
            }

            // R6.3: a donor already told this evening about a drive on the day they become eligible has
            // been told what they need to know (the drive notice only reaches donors eligible by its
            // date). The cycle is still recorded, against that drive notice, so the follow-up and the
            // next run treat this reminder as sent.
            if ($state === null && ($told = $this->driveNoticeForEligibleDate($user->id, $eligibleOn)) !== null) {
                DB::table('donor_eligibility_reminders')->updateOrInsert(
                    $cycle,
                    ['last_sent_at' => $now, 'notification_id' => $told->id],
                );

                return false;
            }

            $notification = $this->notifications->create(
                'DONATION_ELIGIBLE',
                [
                    'message' => sprintf('Eligible to donate from %s. Staff screening is required before donation.', $eligibleOn->format('M j, Y')),
                    'eligible_on' => $eligibleOn->toDateString(),
                    'url' => route('filament.donor.pages.home'),
                ],
                [new NotificationRecipient($user, AccountRole::Donor)],
            );

            DB::table('donor_eligibility_reminders')->updateOrInsert(
                $cycle,
                [
                    'last_sent_at' => $now,
                    'notification_id' => $notification->id,
                ],
            );

            return true;
        }, 3);
    }

    /**
     * The drive reminder this donor received today for a drive that starts on their eligible date.
     * The notice carries the drive's start, so the date is compared, not the drive.
     */
    private function driveNoticeForEligibleDate(int $userId, CarbonInterface $eligibleOn): ?Notification
    {
        return Notification::query()
            ->whereHas('type', fn (Builder $query): Builder => $query->where('code', 'DRIVE_REMINDER'))
            ->whereHas('audience', fn (Builder $query): Builder => $query->where('user_id', $userId))
            ->where('created_at', '>=', now()->startOfDay())
            ->get()
            ->first(fn (Notification $notice): bool => isset($notice->notification['start'])
                // The stored start is a UTC timestamp; the drive's date is the one in the application's own zone.
                && Carbon::parse($notice->notification['start'])->setTimezone(config('app.timezone'))->toDateString() === $eligibleOn->toDateString());
    }

    /**
     * A broker acknowledgement precedes the database acknowledgement. A crash
     * between them may enqueue twice; the contact ledger makes that safe.
     */
    public function dispatchPendingContacts(): void
    {
        foreach (DB::table('eligibility_contact_dispatches')->whereNull('queued_at')->lazyById(200) as $dispatch) {
            DeliverEligibilityReminderContact::dispatch($dispatch->notification_id, $dispatch->user_id)->afterCommit();

            DB::table('eligibility_contact_dispatches')->where('id', $dispatch->id)->update(['queued_at' => now()]);
        }
    }
}
