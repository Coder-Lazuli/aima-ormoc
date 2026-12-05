<?php

namespace App\Jobs;

use App\Enums\AccountRole;
use App\Enums\DonorNotificationGroup;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\NotificationAudience;
use App\Models\User;
use App\Services\Donors\DonorEligibility;
use App\Services\Notifications\NoticeDelivery;
use App\Support\RetryBackoff;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class DeliverEligibilityReminderContact implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        public readonly int $notificationId,
        public readonly int $userId,
    ) {
        $this->afterCommit = true;
    }

    /**
     * Execute the job.
     */
    public function handle(DonorEligibility $eligibility, NoticeDelivery $delivery): void
    {
        $user = User::query()->find($this->userId);
        $donorId = $user?->donor?->id;

        if ($donorId === null) {
            return;
        }

        $contactIds = $user->contacts()->whereNotNull('verified_at')
            ->where('notify', true)->orderBy('id')->pluck('id');

        foreach ($contactIds as $contactId) {
            DB::transaction(function () use ($donorId, $contactId, $eligibility, $delivery): void {
                $donor = Donor::query()->lockForUpdate()->find($donorId);
                $account = $donor?->user?->donorAccount()->lockForUpdate()->first();

                if ($account === null || ! $account->isActive() || $account->operationalNotifBreak?->isRunning() || $account->mutes(DonorNotificationGroup::Eligibility)) {
                    return;
                }

                $audience = NotificationAudience::query()->where('notification_id', $this->notificationId)
                    ->where('user_id', $this->userId)->where('role', AccountRole::Donor)->first();
                $notification = $audience?->notification()->lockForUpdate()->first();
                $type = $notification?->type()->first();

                if ($type === null || ! $type->active || $type->code !== 'DONATION_ELIGIBLE') {
                    return;
                }

                $donation = $eligibility->lastDonation($donor);
                $eligibleOn = $eligibility->eligibleOn($donor);

                if ($donation === null || $eligibleOn === null
                    || ! DB::table('donor_eligibility_reminders')->where([
                        'donor_id' => $donorId, 'donation_timeline_id' => $donation->id,
                        'eligible_on' => $eligibleOn->toDateString(), 'notification_id' => $this->notificationId,
                    ])->exists()
                    || DB::table('eligibility_contact_deliveries')->where([
                        'notification_id' => $this->notificationId, 'contact_id' => $contactId,
                    ])->exists()) {
                    return;
                }

                $contact = Contact::query()->whereKey($contactId)->where('claiming_user_id', $this->userId)
                    ->whereNotNull('verified_at')->where('notify', true)
                    ->lockForUpdate()->first();

                // A contact the system cannot reach (a phone, with the SMS gateway not set up) is skipped
                // before anything is recorded, so it is still owed the reminder.
                if ($contact === null || ! $delivery->send($contact, $type, $notification)) {
                    return;
                }

                DB::table('eligibility_contact_deliveries')->insert([
                    'notification_id' => $this->notificationId,
                    'contact_id' => $contactId,
                    'sent_at' => now(),
                ]);
            });
        }
    }

    /** 10 then 60 seconds, each moved a little either way so retries after a mail failure do not land together (AGENTS.md 6.2). */
    public function backoff(): array
    {
        return RetryBackoff::jittered([10, 60]);
    }
}
