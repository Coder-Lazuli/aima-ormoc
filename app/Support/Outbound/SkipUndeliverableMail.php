<?php

namespace App\Support\Outbound;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;

/**
 * With the outbound guard on (config/outbound.php), takes every recipient on a reserved domain off an email before it is
 * sent, and cancels the email when none is left. One place for every mail the app sends: codes, links, notices and
 * reminders all pass through the mailer.
 */
final class SkipUndeliverableMail
{
    /** @return bool|null false cancels the sending; null lets it go on */
    public function handle(MessageSending $event): ?bool
    {
        if (! OutboundGuard::active()) {
            return null;
        }

        $message = $event->message;
        $left = 0;

        foreach (['to', 'cc', 'bcc'] as $field) {
            /** @var list<Address> $all */
            $all = $message->{'get'.ucfirst($field)}();
            $kept = array_values(array_filter($all, fn (Address $address): bool => ! OutboundGuard::isReservedEmail($address->getAddress())));

            foreach ($all as $address) {
                if (OutboundGuard::isReservedEmail($address->getAddress())) {
                    Log::channel('outbound')->info("Mail to {$address->getAddress()} skipped, a reserved domain that cannot receive mail: {$message->getSubject()}");
                }
            }

            if (count($kept) !== count($all)) {
                $message->{$field}(...$kept);
            }

            $left += count($kept);
        }

        return $left === 0 ? false : null;
    }
}
