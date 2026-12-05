<?php

namespace App\Services\Sms;

use App\Models\Notification;
use App\Models\NotificationType;
use App\Support\Label;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Str;

/**
 * What each text message says. Short, and each one names the system first: Philippine carriers expect the
 * organisation's name in a one-time code, and a person should know who is writing. Links are written out in
 * full, since shortened ones are blocked.
 */
final class SmsText
{
    /** One message is 160 characters; a notice is cut to fit. */
    private const NOTICE_LIMIT = 160;

    public static function otp(string $code, DateTimeInterface $expiresAt): string
    {
        return "Aima Ormoc: your code is {$code}. It expires at {$expiresAt->format('g:i A')}. Do not share it.";
    }

    public static function accountLink(string $url, CarbonInterface $expiresAt, bool $firstPassword): string
    {
        $action = $firstPassword ? 'Set' : 'Reset';

        return "Aima Ormoc: {$action} your password: {$url} It works once and expires {$expiresAt->format('M j, g:i A')}.";
    }

    /** The code a mobile number gets in place of a link: no URL in it, since carriers may filter one. */
    public static function accountCode(string $code, CarbonInterface $expiresAt, bool $firstPassword): string
    {
        $action = $firstPassword ? 'set' : 'reset';

        return "Aima Ormoc: your code to {$action} your password is {$code}. It expires at {$expiresAt->format('g:i A')}. Do not share it.";
    }

    public static function notice(NotificationType $type, Notification $notification): string
    {
        $message = $notification->notification['message'] ?? null;
        $text = is_string($message) && $message !== '' ? $message : (string) $type->description;
        $heading = Label::of($type->code) ?? $type->code;

        return Str::limit("Aima Ormoc: {$heading}. {$text}", self::NOTICE_LIMIT);
    }
}
