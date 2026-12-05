<?php

namespace App\Services\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Delivery through SMS Gateway for Android (capcom6/android-sms-gateway): a POST that the gateway queues, and an
 * Android phone with a SIM sends the text. 202 means queued, not sent: delivery reports are webhooks, which are not used.
 *
 * The same call serves the gateway's three modes, so only the URL and the credentials differ: the phone's own local
 * server (http://<phone-ip>:8080), the public cloud (https://api.sms-gate.app/3rdparty/v1/messages) or a private
 * server. The contract is the gateway's documentation: HTTP Basic with the username and password the app shows, and
 * `textMessage.text` and `phoneNumbers` in a JSON body. A text over 160 characters is split by the gateway.
 *
 * Nothing is logged here, since the message may hold a login code or a reset link. It does not retry: a code is sent
 * while the person waits, and a notice is retried by its queued job.
 */
class SmsGateSender implements SmsSender
{
    public function __construct(
        private readonly string $url,
        private readonly string $username,
        private readonly string $password,
        private readonly int $timeout = 10,
    ) {}

    /**
     * @throws SmsNotConfigured when the gateway URL, username or password is missing
     * @throws SmsDeliveryFailed when the gateway is unreachable or does not accept the message
     */
    public function send(string $to, string $message): void
    {
        if ($this->url === '' || $this->username === '' || $this->password === '') {
            throw SmsNotConfigured::missingCredentials();
        }

        // The stored form of a mobile number, which is also E.164, the form the gateway validates.
        if (preg_match('/^\+639\d{9}$/', $to) !== 1) {
            throw SmsDeliveryFailed::badNumber($to);
        }

        try {
            $response = Http::withBasicAuth($this->username, $this->password)
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout($this->timeout)
                ->post($this->url, ['textMessage' => ['text' => $message], 'phoneNumbers' => [$to]]);
        } catch (ConnectionException $exception) {
            throw SmsDeliveryFailed::unreachable($to, $exception);
        }

        if (! $response->successful()) {
            // The gateway answers an error as {"error", "message", "details"}; anything else is cut short.
            $reason = $response->json('message') ?? $response->body();

            throw SmsDeliveryFailed::refused($to, $response->status(), Str::limit(trim((string) $reason), 120));
        }
    }
}
