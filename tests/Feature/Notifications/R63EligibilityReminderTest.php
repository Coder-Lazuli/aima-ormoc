<?php

use App\Enums\AccountRole;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Enums\DonorAccountStatus;
use App\Enums\DonorNotificationGroup;
use App\Filament\Notifications\CustomDatabaseNotifications;
use App\Jobs\DeliverEligibilityReminderContact;
use App\Mail\NotificationContactMail;
use App\Mail\SmsPreviewMail;
use App\Models\Contact;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\DonorAccount;
use App\Models\DonorOperationalNotifBreak;
use App\Models\Notification;
use App\Models\NotificationType;
use App\Models\User;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use App\Services\Sms\MailSmsSender;
use App\Services\Sms\SmsNotConfigured;
use App\Services\Sms\SmsSender;
use Filament\Facades\Filament;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\BloodUnitFixtures as T;

function eligibilityReminderDonor(?string $donatedAt = '2025-12-26 22:00:00'): User
{
    T::seedReferenceData();
    $user = T::user(T::profile());
    $donor = T::donor($user->profile);
    DonorAccount::factory()->create(['user_id' => $user->id]);

    if ($donatedAt !== null) {
        $attempt = DonationAttempt::factory()->create([
            'donor_id' => $donor->id,
            'status' => DonationAttemptStatus::Donated,
            // One moment (R6.3): the attempt's end and its DONATED entry are written from the same value.
            'ended_at' => $donatedAt,
        ]);
        DonationAttemptTimeline::create([
            'donation_attempt_id' => $attempt->id,
            'action' => DonationAction::Donated,
            'recorded_by' => $attempt->created_by,
            'occured_at' => $donatedAt,
        ]);
    }

    return $user;
}

it('sends once at Ormoc day-before 17:00 using the actual donation date', function (): void {
    $this->travelTo(Carbon::parse('2026-03-25 16:59:59', 'Asia/Manila'));
    $user = eligibilityReminderDonor();

    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 0);
    $this->travelTo(Carbon::parse('2026-03-25 17:00:00', 'Asia/Manila'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->artisan('donors:remind-eligibility')->assertSuccessful();

    $this->assertDatabaseCount('notifications', 1);
    $this->assertDatabaseHas('notification_audience', ['user_id' => $user->id, 'role' => 'DONOR']);
    expect(Notification::query()->sole()->notification['eligible_on'])->toBe('2026-03-26');
});

it('catches up after a missed run and repeats after each thirty-day quiet period', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    eligibilityReminderDonor();

    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->travelTo(Carbon::parse('2026-04-26 09:59:59'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 1);
    $this->travelTo(Carbon::parse('2026-04-26 10:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 2);
    $this->travelTo(Carbon::parse('2026-05-26 10:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 3);
});

it('restarts the quiet period on any in-app receipt even without contact delivery', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->travelTo(Carbon::parse('2026-04-10 12:00:00'));
    app(NotificationService::class)->create('PASSWORD_CHANGED', ['message' => 'Password changed'], [new NotificationRecipient($user, AccountRole::Donor)]);

    $this->travelTo(Carbon::parse('2026-04-26 10:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 2);
    $this->travelTo(Carbon::parse('2026-05-10 12:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 3);
});

it('preserves the reminder quiet period when the donor attempts to clear their inbox', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    $user->update(['termsconditions_consented' => true, 'require_pw_change' => false]);
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->travelTo(Carbon::parse('2026-04-10 12:00:00'));
    $match = app(NotificationService::class)->create('BLOOD_REQUEST_MATCH', ['message' => 'A matching request'], [new NotificationRecipient($user, AccountRole::Donor)]);
    $audience = $match->audience()->sole();
    $this->actingAs($user, 'donor');
    Filament::setCurrentPanel(Filament::getPanel('donor'));

    Livewire::test(CustomDatabaseNotifications::class)
        ->call('removeNotification', (string) $audience->getKey())
        ->call('clearNotifications')
        ->call('markAllNotificationsAsRead');

    $this->assertModelExists($audience);
    $this->travelTo(Carbon::parse('2026-04-26 10:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 2);
    $this->travelTo(Carbon::parse('2026-05-10 12:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 3);
});

it('excludes first-time donors', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    eligibilityReminderDonor(null);

    $this->artisan('donors:remind-eligibility')->assertSuccessful();

    $this->assertDatabaseCount('notifications', 0);
});

// A temporary deferral always has its date (the donors table refuses one without), so only the
// lasting two are without one.
it('blocks lasting deferrals, which have no date', function (DeferralSeverity $severity): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    $user->donor->update(['deferral_status' => $severity, 'deferred_until' => null]);

    $this->artisan('donors:remind-eligibility')->assertSuccessful();

    $this->assertDatabaseCount('notifications', 0);
})->with([DeferralSeverity::Indefinite, DeferralSeverity::Permanent]);

it('extends the interval for temporary deferral and self-resolves on its date', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    $user->donor->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => '2026-04-10']);
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 0);

    $this->travelTo(Carbon::parse('2026-04-09 17:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    expect(Notification::query()->sole()->notification['eligible_on'])->toBe('2026-04-10');
});

it('does not shorten the interval when a deferral expires or is lifted', function (?DeferralSeverity $severity): void {
    $this->travelTo(Carbon::parse('2026-03-20 17:00:00'));
    $user = eligibilityReminderDonor();
    $user->donor->update(['deferral_status' => $severity, 'deferred_until' => $severity ? '2026-03-20' : null]);

    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 0);
    $this->travelTo(Carbon::parse('2026-03-25 17:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    expect(Notification::query()->sole()->notification['eligible_on'])->toBe('2026-03-26');
})->with(['lifted' => [null], 'temporary expired' => [DeferralSeverity::Temporary]]);

it('sends nothing and consumes no cycle while the donor has Eligibility reminders switched off (R6.4)', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    $optOut = $user->donorAccount->notificationOptOuts()->create(['group' => DonorNotificationGroup::Eligibility]);
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 0);
    $this->assertDatabaseCount('donor_eligibility_reminders', 0);

    $optOut->delete();
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 1);
});

it('catches up once after an inactive account is reactivated', function (DonorAccountStatus $status): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    $user->donorAccount->update(['active_status' => $status]);
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 0);

    $user->donorAccount->update(['active_status' => DonorAccountStatus::Active]);
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 1);
})->with([DonorAccountStatus::Deactivated, DonorAccountStatus::Suspended]);

it('suppresses during an operational break and catches up at its expiry', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    DonorOperationalNotifBreak::create(['donor_acc_id' => $user->donorAccount->id, 'break_until' => '2026-04-01 10:00:00']);
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 0);

    $this->travelTo(Carbon::parse('2026-04-01 10:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 1);
});

it('skips a disabled reminder type without consuming the cycle', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    eligibilityReminderDonor();
    NotificationType::query()->where('code', 'DONATION_ELIGIBLE')->update(['active' => false]);
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 0);

    NotificationType::query()->where('code', 'DONATION_ELIGIBLE')->update(['active' => true]);
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 1);
});

it('stops the previous cycle after another completed donation', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $previousAttempt = $user->donor->donationAttempts()->first();
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $user->donor->id,
        'blood_bank_id' => $previousAttempt->blood_bank_id,
        'created_by' => $previousAttempt->created_by,
        'status' => DonationAttemptStatus::Donated,
        'ended_at' => '2026-04-01 11:00:00',
    ]);
    DonationAttemptTimeline::create([
        'donation_attempt_id' => $attempt->id,
        'recorded_by' => $attempt->created_by,
        'action' => DonationAction::Donated,
        'occured_at' => '2026-04-01 11:00:00',
    ]);
    $this->travelTo(Carbon::parse('2026-05-26 10:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 1);

    $this->travelTo(Carbon::parse('2026-06-29 17:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 2);
    expect(Notification::query()->latest('id')->first()->notification['eligible_on'])->toBe('2026-06-30');
});

it('starts a later eligibility date without carrying forward the old reminder', function (): void {
    $this->travelTo(Carbon::parse('2026-03-25 17:00:00'));
    $user = eligibilityReminderDonor();
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $user->donor->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => '2026-05-01']);
    $this->travelTo(Carbon::parse('2026-04-24 17:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 1);

    $this->travelTo(Carbon::parse('2026-04-30 17:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 2);
});

it('delivers an eligibility email only once when its contact job retries', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    Contact::create([
        'contact' => 'eligible-reminder@example.com', 'kind' => 'EMAIL',
        'claiming_user_id' => $user->id, 'user_claimed_at' => now(),
        'verified_at' => now(), 'notify' => true, 'created_at' => now(),
    ]);
    Queue::fake([DeliverEligibilityReminderContact::class]);
    Mail::fake();
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $notification = Notification::query()->sole();
    $job = new DeliverEligibilityReminderContact($notification->id, $user->id);

    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    Mail::assertSentCount(1);
    Mail::assertSent(NotificationContactMail::class, fn ($mail): bool => $mail->hasTo('eligible-reminder@example.com'));
    Queue::assertPushed(DeliverEligibilityReminderContact::class, 1);
});

it('sends the eligibility reminder to a phone contact once, as a text message (R6.3)', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    Contact::create([
        'contact' => '+639171234567', 'kind' => 'PHONE_NUMBER',
        'claiming_user_id' => $user->id, 'user_claimed_at' => now(),
        'verified_at' => now(), 'notify' => true, 'created_at' => now(),
    ]);
    app()->instance(SmsSender::class, new MailSmsSender);
    Queue::fake([DeliverEligibilityReminderContact::class]);
    Mail::fake();
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $job = new DeliverEligibilityReminderContact(Notification::query()->sole()->id, $user->id);

    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    Mail::assertSentCount(1);
    Mail::assertSent(SmsPreviewMail::class, fn (SmsPreviewMail $mail): bool => $mail->hasTo('639171234567@sms.invalid'));
    $this->assertDatabaseCount('eligibility_contact_deliveries', 1);
});

it('leaves a phone contact owed the reminder while text messages cannot be sent (R6.3)', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    Contact::create([
        'contact' => '+639171234567', 'kind' => 'PHONE_NUMBER',
        'claiming_user_id' => $user->id, 'user_claimed_at' => now(),
        'verified_at' => now(), 'notify' => true, 'created_at' => now(),
    ]);
    app()->instance(SmsSender::class, new class implements SmsSender
    {
        public function send(string $to, string $message): void
        {
            throw SmsNotConfigured::inProduction('test');
        }
    });
    Queue::fake([DeliverEligibilityReminderContact::class]);
    Mail::fake();
    $this->artisan('donors:remind-eligibility')->assertSuccessful();

    app()->call([new DeliverEligibilityReminderContact(Notification::query()->sole()->id, $user->id), 'handle']);

    Mail::assertNothingSent();
    $this->assertDatabaseCount('eligibility_contact_deliveries', 0);
});

it('shows a private reminder with a donor-home link in-app and in email', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    $user->update(['termsconditions_consented' => true, 'require_pw_change' => false]);
    $other = eligibilityReminderDonor(null);
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $notification = Notification::query()->sole();
    $url = route('filament.donor.pages.home');
    $mail = new NotificationContactMail($notification->type()->firstOrFail(), $notification);

    $mail->assertSeeInHtml('Staff screening is required');
    $mail->assertSeeInHtml('href="'.$url.'"', false);
    $mail->assertSeeInText($url);
    $this->actingAs($user, 'donor');
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    Livewire::test(CustomDatabaseNotifications::class)->assertSee('Staff screening is required');
    $this->actingAs($other, 'donor');
    Livewire::test(CustomDatabaseNotifications::class)->assertDontSee('Staff screening is required');
});

it('keeps in-app receipt when the email is muted or unverified', function (bool $verified, bool $notify): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    Contact::create([
        'contact' => 'quiet-reminder@example.com', 'kind' => 'EMAIL',
        'claiming_user_id' => $user->id, 'user_claimed_at' => now(),
        'verified_at' => $verified ? now() : null, 'notify' => $notify, 'created_at' => now(),
    ]);
    Mail::fake();

    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    app()->call([new DeliverEligibilityReminderContact(Notification::query()->sole()->id, $user->id), 'handle']);

    $this->assertDatabaseCount('notifications', 1);
    $this->assertDatabaseHas('notification_audience', ['user_id' => $user->id, 'role' => 'DONOR']);
    Mail::assertNothingSent();
})->with(['muted' => [true, false], 'unverified' => [false, true]]);

it('does not deliver a queued reminder after eligibility or preferences change', function (string $change): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    $contact = Contact::create([
        'contact' => 'late-reminder@example.com', 'kind' => 'EMAIL',
        'claiming_user_id' => $user->id, 'user_claimed_at' => now(),
        'verified_at' => now(), 'notify' => true, 'created_at' => now(),
    ]);
    Queue::fake([DeliverEligibilityReminderContact::class]);
    Mail::fake();
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    match ($change) {
        'deactivated' => $user->donorAccount->update(['active_status' => DonorAccountStatus::Deactivated]),
        'paused' => DonorOperationalNotifBreak::create(['donor_acc_id' => $user->donorAccount->id, 'break_until' => now()->addDay()]),
        'deferred' => $user->donor->update(['deferral_status' => DeferralSeverity::Indefinite]),
        'postponed' => $user->donor->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => '2026-05-01']),
        // A later donation moves the one moment (R6.3): the attempt's end and its DONATED entry together.
        'new donation' => [
            $user->donor->donationAttempts()->update(['ended_at' => '2026-03-27 09:00:00']),
            $user->donor->donationAttempts()->first()->timeline()->where('action', DonationAction::Donated)->update(['occured_at' => '2026-03-27 09:00:00']),
        ],
        'contact released' => $contact->update(['claiming_user_id' => null]),
        'type disabled' => NotificationType::query()->where('code', 'DONATION_ELIGIBLE')->update(['active' => false]),
    };

    app()->call([new DeliverEligibilityReminderContact(Notification::query()->sole()->id, $user->id), 'handle']);

    Mail::assertNothingSent();
    Queue::assertPushed(DeliverEligibilityReminderContact::class, 1);
    $this->assertDatabaseCount('eligibility_contact_deliveries', 0);
})->with(['deactivated', 'paused', 'deferred', 'postponed', 'new donation', 'contact released', 'type disabled']);

it('preserves quiet-period history when a later deferral date is lifted again', function (): void {
    $this->travelTo(Carbon::parse('2026-03-25 17:00:00'));
    $user = eligibilityReminderDonor();
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $user->donor->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => '2026-05-01']);
    $this->travelTo(Carbon::parse('2026-04-30 17:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $user->donor->update(['deferral_status' => null, 'deferred_until' => null]);

    $this->travelTo(Carbon::parse('2026-05-02 17:00:00'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();

    $this->assertDatabaseCount('notifications', 2);
});

it('retries a failed contact without resending to the contact already delivered', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    foreach (['first-reminder@example.com', 'second-reminder@example.com'] as $email) {
        Contact::create([
            'contact' => $email, 'kind' => 'EMAIL', 'claiming_user_id' => $user->id,
            'user_claimed_at' => now(), 'verified_at' => now(), 'notify' => true, 'created_at' => now(),
        ]);
    }
    $transport = new class extends AbstractTransport
    {
        /** @var list<string> */
        public array $accepted = [];

        public bool $failOnce = true;

        protected function doSend(SentMessage $message): void
        {
            $recipient = $message->getEnvelope()->getRecipients()[0]->getAddress();

            if ($recipient === 'second-reminder@example.com' && $this->failOnce) {
                $this->failOnce = false;

                throw new TransportException('Temporary mail transport failure');
            }

            $this->accepted[] = $recipient;
        }

        public function __toString(): string
        {
            return 'eligibility-retry-test';
        }
    };
    Mail::extend('eligibility-retry-test', fn (): AbstractTransport => $transport);
    config(['mail.default' => 'eligibility-retry-test', 'mail.mailers.eligibility-retry-test' => ['transport' => 'eligibility-retry-test']]);
    Queue::fake([DeliverEligibilityReminderContact::class]);
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $job = new DeliverEligibilityReminderContact(Notification::query()->sole()->id, $user->id);

    expect(fn () => app()->call([$job, 'handle']))->toThrow(TransportException::class);
    $this->assertDatabaseCount('eligibility_contact_deliveries', 1);
    app()->call([$job, 'handle']);

    expect($transport->accepted)->toBe(['first-reminder@example.com', 'second-reminder@example.com']);
    $this->assertDatabaseCount('eligibility_contact_deliveries', 2);
    Queue::assertPushed(DeliverEligibilityReminderContact::class, 1);
});

it('recovers a failed queue enqueue without recreating the in-app reminder', function (): void {
    $this->travelTo(Carbon::parse('2026-03-27 10:00:00'));
    $user = eligibilityReminderDonor();
    $broker = new class extends SyncQueue
    {
        public bool $failOnce = true;

        /** @var list<DeliverEligibilityReminderContact> */
        public array $accepted = [];

        public function push(mixed $job, mixed $data = '', mixed $queue = null): int
        {
            if ($this->failOnce) {
                $this->failOnce = false;

                throw new RuntimeException('Broker temporarily unavailable');
            }

            $this->accepted[] = $job;

            return count($this->accepted);
        }
    };
    Queue::extend('eligibility-enqueue-test', fn (): ConnectorInterface => new class($broker) implements ConnectorInterface
    {
        public function __construct(private readonly SyncQueue $broker) {}

        public function connect(array $config): SyncQueue
        {
            return $this->broker;
        }
    });
    config(['queue.default' => 'eligibility-enqueue-test', 'queue.connections.eligibility-enqueue-test' => ['driver' => 'eligibility-enqueue-test']]);

    expect(fn () => Artisan::call('donors:remind-eligibility'))->toThrow(RuntimeException::class, 'Broker temporarily unavailable');
    $this->assertDatabaseCount('notifications', 1);
    $this->assertDatabaseHas('eligibility_contact_dispatches', ['user_id' => $user->id, 'queued_at' => null]);
    $this->artisan('donors:remind-eligibility')->assertSuccessful();
    $this->artisan('donors:remind-eligibility')->assertSuccessful();

    $this->assertDatabaseCount('notifications', 1);
    expect($broker->accepted)->toHaveCount(1);
    expect($broker->accepted[0]->userId)->toBe($user->id);
});
