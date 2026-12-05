<?php

use App\Mail\SmsPreviewMail;
use App\Services\Sms\GuardedSmsSender;
use App\Services\Sms\LogSmsSender;
use App\Services\Sms\MailSmsSender;
use App\Services\Sms\SmsDeliveryFailed;
use App\Services\Sms\SmsGateSender;
use App\Services\Sms\SmsNotConfigured;
use App\Services\Sms\SmsSender;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/*
| R6.1 / R1.6 / R1.17 — text messages to a mobile number (Backlog B11): the `smsgate` sender sends through SMS Gateway
| for Android; the `mail` sender stands in for the phone by emailing the message to an address that cannot exist.
*/

it('emails the text message to an address made from the number, readable as it would be on the phone', function (): void {
    Mail::fake();

    (new MailSmsSender)->send('+639171234567', 'Aima Ormoc: your code is 482913.');

    Mail::assertSent(SmsPreviewMail::class, fn (SmsPreviewMail $mail): bool => $mail->hasTo('639171234567@sms.invalid')
        && $mail->message === 'Aima Ormoc: your code is 482913.'
        && $mail->number === '+63 917 123 4567'
        && $mail->assertSeeInText('Aima Ormoc: your code is 482913.'));
});

it('writes the text message to the log when that is the sender', function (): void {
    Log::shouldReceive('info')->once()->with('SMS to +639171234567: Aima Ormoc: your code is 482913.');

    (new LogSmsSender)->send('+639171234567', 'Aima Ormoc: your code is 482913.');
});

it('refuses to send a text message in production, so a code or link is never left in a log or shown as sent (R1.6, R1.17)', function (SmsSender $sender): void {
    Mail::fake();
    Log::spy();
    $original = app()['env'];
    app()['env'] = 'production';

    try {
        expect(fn () => $sender->send('+639171234567', 'Aima Ormoc: your code is 482913.'))->toThrow(SmsNotConfigured::class);
    } finally {
        app()['env'] = $original;
    }

    Mail::assertNothingSent();
    Log::shouldNotHaveReceived('info');
})->with([
    'mail' => fn () => new MailSmsSender,
    'log' => fn () => new LogSmsSender,
]);

it('posts the text message to the gateway as its documentation asks, with Basic credentials (R6.1, R1.6)', function (): void {
    Http::fake(['*' => Http::response(['id' => 'msg-1', 'status' => 'queued'], 202)]);

    (new SmsGateSender('https://gate.test/3rdparty/v1/messages', 'user-1', 'secret-pass'))->send('+639171234567', 'Aima Ormoc: your code is 482913.');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://gate.test/3rdparty/v1/messages'
        && $request->header('Authorization') === ['Basic '.base64_encode('user-1:secret-pass')]
        && $request->data() === ['textMessage' => ['text' => 'Aima Ormoc: your code is 482913.'], 'phoneNumbers' => ['+639171234567']]);
});

it('sends nothing and says the gateway is not set up when a setting is missing (R6.1)', function (string $url, string $username, string $password): void {
    Http::fake();

    expect(fn () => (new SmsGateSender($url, $username, $password))->send('+639171234567', 'Aima Ormoc: your code is 482913.'))
        ->toThrow(SmsNotConfigured::class);

    Http::assertNothingSent();
})->with([
    'no url' => ['', 'user-1', 'secret-pass'],
    'no username' => ['https://gate.test/3rdparty/v1/messages', '', 'secret-pass'],
    'no password' => ['https://gate.test/3rdparty/v1/messages', 'user-1', ''],
]);

it('refuses a number that is not a Philippine mobile number in its stored form, and sends nothing', function (string $number): void {
    Http::fake();

    expect(fn () => (new SmsGateSender('https://gate.test/3rdparty/v1/messages', 'user-1', 'secret-pass'))->send($number, 'Aima Ormoc: your code is 482913.'))
        ->toThrow(SmsDeliveryFailed::class);

    Http::assertNothingSent();
})->with([
    'local form' => '09171234567',
    'landline' => '+6328123456',
    'other country' => '+15551234567',
]);

it('fails with the status, the gateway\'s reason and a masked number, and leaks neither the text, the password nor the number, when the gateway refuses (R6.1)', function (int $status): void {
    Http::fake(['*' => Http::response(['error' => 'Failed', 'message' => 'The gateway said no', 'details' => []], $status)]);

    try {
        (new SmsGateSender('https://gate.test/3rdparty/v1/messages', 'user-1', 'secret-pass'))->send('+639171234567', 'Aima Ormoc: your code is 482913.');
        $this->fail('The gateway refused the message, so the sender must throw.');
    } catch (SmsDeliveryFailed $exception) {
        expect($exception->getMessage())
            ->toContain("HTTP {$status}")
            ->toContain('The gateway said no')
            ->toContain('***4567')
            ->not->toContain('+639171234567')
            ->not->toContain('482913')
            ->not->toContain('secret-pass');
    }
})->with([400, 401, 403, 429, 503]);

it('fails with a masked number when the gateway cannot be reached (R6.1)', function (): void {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out for https://gate.test/3rdparty/v1/messages'));

    expect(fn () => (new SmsGateSender('https://gate.test/3rdparty/v1/messages', 'user-1', 'secret-pass'))->send('+639171234567', 'Aima Ormoc: your code is 482913.'))
        ->toThrow(SmsDeliveryFailed::class, '***4567');
});

it('is the sender when SMS_SENDER is smsgate, behind the outbound guard', function (): void {
    config(['sms.sender' => 'smsgate', 'sms.gate.url' => 'https://gate.test/3rdparty/v1/messages', 'sms.gate.username' => 'user-1', 'sms.gate.password' => 'secret-pass']);
    Http::fake(['*' => Http::response(['id' => 'msg-1', 'status' => 'queued'], 202)]);

    $sender = app(SmsSender::class);
    $sender->send('+639171234567', 'Hello');

    expect($sender)->toBeInstanceOf(GuardedSmsSender::class);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://gate.test/3rdparty/v1/messages');
});
