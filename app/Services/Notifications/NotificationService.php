<?php

namespace App\Services\Notifications;

use App\Enums\AccountRole;
use App\Enums\NotificationCategory;
use App\Jobs\DeliverNotificationContact;
use App\Jobs\DeliverNotificationPush;
use App\Models\Contact;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\User;
use App\Models\UserPushToken;
use App\Models\UserWebPushSubscription;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class NotificationService
{
    public function create(string $code, array $payload, iterable $recipients = []): Notification
    {
        $type = NotificationType::query()
            ->where('code', $code)
            ->first();

        if ($type === null) {
            throw new RuntimeException("Unknown notification type [{$code}].");
        }

        if (! $type->active) {
            throw new RuntimeException("Inactive notification type [{$code}].");
        }

        $recipients = $this->deduplicateRecipients($recipients);

        return DB::transaction(function () use ($type, $payload, $recipients): Notification {
            $notification = Notification::create([
                'type' => $type->id,
                'notification' => $payload,
                'created_at' => now(),
            ]);

            if ($recipients !== []) {
                NotificationAudience::query()->insert(
                    array_map(fn (NotificationRecipient $recipient): array => [
                        'user_id' => $recipient->user->id,
                        'notification_id' => $notification->id,
                        'role' => $recipient->role->value,
                        'read' => false,
                    ], $recipients),
                );

                // R6.1: the phones of the recipients who have one, whatever their contacts; the job checks the donor's list
                // shows the notice. Asked once for all recipients, so a broadcast does not queue a job per donor without a phone.
                $ids = array_map(fn (NotificationRecipient $recipient): int => $recipient->user->id, $recipients);
                $withPhone = UserPushToken::query()->whereIn('user_id', $ids)->pluck('user_id')
                    ->merge(UserWebPushSubscription::query()->whereIn('user_id', $ids)->pluck('user_id'))
                    ->unique()->flip();

                foreach ($recipients as $recipient) {
                    if ($withPhone->has($recipient->user->id)) {
                        DeliverNotificationPush::dispatch($notification->id, $recipient->user->id)->afterCommit();
                    }

                    if ($this->roleCanReceiveContactDelivery($type, $recipient->role)) {
                        if ($type->code === 'DONATION_ELIGIBLE') {
                            DB::table('eligibility_contact_dispatches')->insert([
                                'notification_id' => $notification->id,
                                'user_id' => $recipient->user->id,
                            ]);

                            continue;
                        }

                        DeliverNotificationContact::dispatch($notification->id, $recipient->user->id)
                            ->afterCommit();
                    }
                }
            }

            return $notification;
        });
    }

    public function canAttemptContactDelivery(
        NotificationType $type,
        User $user,
        AccountRole $role,
    ): bool {
        if ($type->category === NotificationCategory::Security) {
            return $this->deliverableContacts($type, $user)->isNotEmpty();
        }

        return $role === AccountRole::Donor
            && $this->deliverableContacts($type, $user)->isNotEmpty();
    }

    /**
     * R6.1: the contacts a notice may be sent to. Always verified ones. A person's own switch (`contacts.notify`) governs
     * operational notices only: a security notice reaches every verified contact whatever it says (B73).
     *
     * @return Collection<int, Contact>
     */
    public function deliverableContacts(NotificationType $type, User $user): Collection
    {
        return $user->contacts()
            ->whereNotNull('verified_at')
            ->when($type->category !== NotificationCategory::Security, fn ($contacts) => $contacts->where('notify', true))
            ->get();
    }

    private function roleCanReceiveContactDelivery(
        NotificationType $type,
        AccountRole $role,
    ): bool {
        return $type->category === NotificationCategory::Security
            || $role === AccountRole::Donor;
    }

    private function deduplicateRecipients(iterable $recipients): array
    {
        $unique = [];

        foreach ($recipients as $recipient) {
            $unique[$recipient->user->id] ??= $recipient;
        }

        return array_values($unique);
    }
}
