<?php

namespace App\Services\Otp;

use App\Models\Contact;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;

/**
 * Default delivery backend: writes the code to the application log. Used in
 * development and in tests until a real SMS/email provider is wired in.
 */
class LogOtpSender implements OtpSender
{
    public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
    {
        Log::info("OTP {$code} for {$target->kind->value} {$target->contact} expires {$expiresAt->format('c')}");
    }
}
