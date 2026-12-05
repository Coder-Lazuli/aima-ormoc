<?php

/*
 * The outbound guard — a pilot server with made-up contacts on its accounts must not send to addresses that cannot
 * receive mail, nor text a number that is not the team's. Off by default, ignored in production.
 */

use App\Services\Sms\GuardedSmsSender;
use App\Services\Sms\SmsSender;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Address;

/** Every address the in-memory mailer was asked to deliver to, across all messages. */
function deliveredTo(): array
{
    return Mail::getSymfonyTransport()->messages()
        ->flatMap(fn ($sent) => array_map(fn (Address $address): string => $address->getAddress(), $sent->getEnvelope()->getRecipients()))
        ->values()
        ->all();
}

/** A sender that only remembers what it was given. */
function recordingSms(): SmsSender
{
    return new class implements SmsSender
    {
        /** @var list<string> */
        public array $to = [];

        public function send(string $to, string $message): void
        {
            $this->to[] = $to;
        }
    };
}

it('takes reserved addresses off an email and sends it to the real ones, and sends nothing when none is left', function (): void {
    config(['outbound.guard' => true]);

    Mail::raw('Hello', fn ($mail) => $mail->to(['real.person@gmail.com', 'seeded@example.com', 'drive@mail.example.org', 'other@donor.test'])->subject('Notice'));

    expect(deliveredTo())->toBe(['real.person@gmail.com']);

    Mail::raw('Hello', fn ($mail) => $mail->to('seeded@example.com')->subject('Notice'));

    expect(deliveredTo())->toBe(['real.person@gmail.com']);
});

it('sends to every address when the guard is off, and in production even when it is on', function (): void {
    config(['outbound.guard' => false]);
    Mail::raw('Hello', fn ($mail) => $mail->to('seeded@example.com')->subject('Notice'));

    config(['outbound.guard' => true]);
    $original = app()['env'];
    app()['env'] = 'production';

    try {
        Mail::raw('Hello', fn ($mail) => $mail->to('other@example.org')->subject('Notice'));
    } finally {
        app()['env'] = $original;
    }

    expect(deliveredTo())->toBe(['seeded@example.com', 'other@example.org']);
});

it('texts only the team\'s numbers while guarded, however the number is written, and everyone when it is off or in production', function (): void {
    // The setting is typed by hand, in any of the forms the app accepts for a mobile number.
    config(['uat.phones' => ['09170000001', '+63 917 000 0002', '9170000003', '63-917-000-0004']]);
    $inner = recordingSms();
    $sender = new GuardedSmsSender($inner);

    config(['outbound.guard' => true]);
    foreach (['+639170000001', '+639170000002', '+639170000003', '+639170000004', '09170000001', '+639171711000'] as $number) {
        $sender->send($number, 'code');
    }

    // The last, a stranger's, is skipped; the number written 09… is the same number as the stored +639….
    expect($inner->to)->toBe(['+639170000001', '+639170000002', '+639170000003', '+639170000004', '09170000001']);

    $inner->to = [];
    config(['outbound.guard' => false]);
    $sender->send('+639171711000', 'anyone');

    config(['outbound.guard' => true]);
    $original = app()['env'];
    app()['env'] = 'production';

    try {
        $sender->send('+639171711001', 'anyone');
    } finally {
        app()['env'] = $original;
    }

    expect($inner->to)->toBe(['+639171711000', '+639171711001']);
});
