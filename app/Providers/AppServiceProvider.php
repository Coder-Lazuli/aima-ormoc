<?php

namespace App\Providers;

use App\Auth\Responses\RequirePasswordChangeLoginResponse;
use App\Auth\RoleAccountUserProvider;
use App\Enums\DonorAccountStatus;
use App\Services\AccountLinks\AccountCodeSender;
use App\Services\AccountLinks\AccountLinkSender;
use App\Services\AccountLinks\LogAccountCodeSender;
use App\Services\AccountLinks\LogAccountLinkSender;
use App\Services\AccountLinks\LogFallbackAccountCodeSender;
use App\Services\AccountLinks\LogFallbackAccountLinkSender;
use App\Services\AccountLinks\MailAccountCodeSender;
use App\Services\AccountLinks\MailAccountLinkSender;
use App\Services\Otp\LogFallbackOtpSender;
use App\Services\Otp\LogOtpSender;
use App\Services\Otp\MailOtpSender;
use App\Services\Otp\OtpSender;
use App\Services\Otp\OtpSenderGuard;
use App\Services\Push\FcmPushSender;
use App\Services\Push\LogPushSender;
use App\Services\Push\MinishlinkWebPushSender;
use App\Services\Push\PushSender;
use App\Services\Push\WebPushSender;
use App\Services\Sms\GuardedSmsSender;
use App\Services\Sms\LogSmsSender;
use App\Services\Sms\MailSmsSender;
use App\Services\Sms\SmsGateSender;
use App\Services\Sms\SmsSender;
use App\Support\Label;
use App\Support\Outbound\SkipUndeliverableMail;
use App\Support\When;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as LoginResponseContract;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // How text messages reach a mobile number: SMS Gateway for Android, written to the log, or emailed to Mailpit (B11).
        // The gateway reaches real phones, so the outbound guard (OUTBOUND_GUARD) stands in front of it.
        $this->app->bind(SmsSender::class, fn() => match (config('sms.sender')) {
            'smsgate' => new GuardedSmsSender(new SmsGateSender(
                url: (string) config('sms.gate.url'),
                username: (string) config('sms.gate.username'),
                password: (string) config('sms.gate.password'),
            )),
            'log' => new LogSmsSender,
            'mail' => new MailSmsSender,
            default => throw new \RuntimeException('Unsupported SMS sender: ' . config('sms.sender')),
        });

        // How a push reaches a donor's phone (R6.1, B176): Firebase Cloud Messaging, or written to the log. The outbound guard
        // is applied per donor in PushDelivery, since a push is addressed to a phone, not to a contact.
        $this->app->bind(PushSender::class, fn() => match (config('push.sender')) {
            'fcm' => new FcmPushSender(config('push.fcm.project_id'), config('push.fcm.credentials')),
            'log' => new LogPushSender,
            default => throw new \RuntimeException('Unsupported push sender: ' . config('push.sender')),
        });

        // How a push reaches a donor's browser (R6.1, B176): through the browser's own push service, signed with this server's
        // VAPID keys. The subject is the site's address, never a person's email, since the push services receive it.
        $this->app->bind(WebPushSender::class, fn() => new MinishlinkWebPushSender(
            config('push.web.public_key'),
            config('push.web.private_key'),
            (string) config('push.web.subject'),
        ));

        // How codes reach people: written to the log, or emailed (a phone contact gets a text message).
        // Outside production an emailed or texted code is also written to storage/logs/otp.log (OTP_LOG_FALLBACK), so a
        // slow or lost message does not stop a tester.
        $this->app->bind(OtpSender::class, fn() => match (config('otp.sender')) {
            'log' => new LogOtpSender,
            'mail' => $this->withLogFallback(new MailOtpSender($this->app->make(SmsSender::class))),
            default => throw new \RuntimeException('Unsupported OTP sender: ' . config('otp.sender')),
        });

        // R1.17: how account links reach people: written to the log, or emailed (a phone contact gets a text message).
        // Outside production an emailed link is also written to storage/logs/otp.log (OTP_LOG_FALLBACK).
        $this->app->bind(AccountLinkSender::class, fn() => match (config('account-links.sender')) {
            'log' => new LogAccountLinkSender,
            'mail' => $this->withLogFallback(new MailAccountLinkSender($this->app->make(SmsSender::class))),
            default => throw new \RuntimeException('Unsupported account link sender: ' . config('account-links.sender')),
        });

        // R1.9: the code a mobile number gets in place of a link, by the same setting: written to the log, or sent as a text message.
        $this->app->bind(AccountCodeSender::class, fn() => match (config('account-links.sender')) {
            'log' => new LogAccountCodeSender,
            'mail' => $this->withLogFallback(new MailAccountCodeSender($this->app->make(SmsSender::class))),
            default => throw new \RuntimeException('Unsupported account link sender: ' . config('account-links.sender')),
        });

        /*
         * The three role-specific user providers must be registered before any
         * guard resolves one. Left unregistered, every request touching the
         * `web`/`facility`/`donor` guards throws "Authentication user provider
         * [app-admin] is not defined". Registered here rather than in boot()
         * because config/auth.php is read lazily and the theme resolver reaches
         * for these guards while the Filament panel providers are constructed.
         */
        $this->registerRoleAccountProviders();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDonorApiRateLimits();

        // Development only (DEMO_FIXED_IDS): the demo script's live-made records take the ids printed ahead. The public release
        // leaves the demo tooling out (scripts/export-public.sh), hence the class name as a string and the check.
        $demoFixedIds = 'App\Support\Demo\DemoFixedIds';
        if (class_exists($demoFixedIds)) {
            $demoFixedIds::register();
        }

        // With OUTBOUND_GUARD on (never in production), no email goes to a reserved address such as example.com.
        Event::listen(MessageSending::class, SkipUndeliverableMail::class);

        // R1.3: production does not start when sign-in codes could only be written to the log.
        OtpSenderGuard::assertDeliversCodes($this->app->environment(), (string) config('otp.sender'), (string) config('mail.default'));

        $this->app->bind(LoginResponseContract::class, RequirePasswordChangeLoginResponse::class);
        // Paginator::useTailwind();
        // One password rule for every place a person chooses a password (the
        // link pages, the profile change form, the forced change): at least ten
        // characters with letters, numbers and symbols.
        // A stored code with no label of its own (UNITS_ON_SITE) reads as a sentence wherever a column or an entry
        // shows it; anything with its own formatting, and every enum, keeps that.
        $readable = fn(mixed $state): mixed => Label::isCode($state) ? Label::of($state) : $state;
        TextColumn::configureUsing(fn(TextColumn $column) => $column->formatStateUsing($readable));
        TextEntry::configureUsing(fn(TextEntry $entry) => $entry->formatStateUsing($readable));

        // How a moment reads on screen (App\Support\When): Today or Tomorrow with the time, otherwise the date.
        // Hovering shows the whole timestamp.
        TextColumn::macro('moment', function (): TextColumn {
            /** @var TextColumn $this */
            return $this
                ->formatStateUsing(fn($state): ?string => When::moment($state, $this->getTimezone()))
                ->tooltip(fn($state): ?string => When::full($state, $this->getTimezone()));
        });
        TextColumn::macro('day', function (): TextColumn {
            /** @var TextColumn $this */
            return $this->formatStateUsing(fn($state): ?string => When::day($state, $this->getTimezone()));
        });
        TextEntry::macro('moment', function (): TextEntry {
            /** @var TextEntry $this */
            return $this
                ->formatStateUsing(fn($state): ?string => When::moment($state, $this->getTimezone()))
                ->tooltip(fn($state): ?string => When::full($state, $this->getTimezone()));
        });
        TextEntry::macro('day', function (): TextEntry {
            /** @var TextEntry $this */
            return $this->formatStateUsing(fn($state): ?string => When::day($state, $this->getTimezone()));
        });

        Password::defaults(fn(): Password => Password::min(10)->letters()->numbers()->symbols());
    }

    /**
     * Web 10.3: the donor API is consumed by an untrusted client, so every route is limited, with numbers like the web's.
     *
     * - `donor-api-sign-in`: login and verify. Wrong passwords are counted per email (with the address, so a clinic on one
     *   wifi does not share five attempts) and a code's guesses per temporary token, five a minute each; and one address
     *   gets thirty calls a minute over both, as a ceiling against probing many accounts. The ceiling's key is the
     *   same for both routes, so they share it.
     * - `donor-api-public`: the lookups that need no sign-in, 60 a minute per address (the web's public pages).
     * - `donor-api`: every signed-in route, per donor: a burst of 20 in 10 seconds and 120 a minute, as the web's donor
     *   panel (`donor-interactions`) does.
     */
    /**
     * The delivery, with every code or link also written to the OTP log, outside production and unless OTP_LOG_FALLBACK
     * is off.
     */
    private function withLogFallback(OtpSender|AccountLinkSender|AccountCodeSender $delivery): OtpSender|AccountLinkSender|AccountCodeSender
    {
        if ($this->app->isProduction() || ! config('otp.log_fallback')) {
            return $delivery;
        }

        return match (true) {
            $delivery instanceof OtpSender => new LogFallbackOtpSender($delivery),
            $delivery instanceof AccountLinkSender => new LogFallbackAccountLinkSender($delivery),
            default => new LogFallbackAccountCodeSender($delivery),
        };
    }

    private function configureDonorApiRateLimits(): void
    {
        RateLimiter::for('donor-api-sign-in', function (Request $request): array {
            $address = (string) $request->ip();
            $token = $request->input('temp_token');

            $subject = $request->is('*/auth/verify') && is_string($token) && $token !== ''
                ? 'token:' . sha1($token)
                : 'email:' . sha1(Str::lower((string) $request->input('email'))) . '|' . $address;

            return [
                Limit::perMinute(5)->by($subject),
                Limit::perMinute(30)->by('ip:' . $address),
            ];
        });

        RateLimiter::for('donor-api-public', fn(Request $request): Limit => Limit::perMinute(60)->by('ip:' . $request->ip()));

        // Reporting a position: ten a minute per donor, an anti-abuse cap as the donor panel's actions have; a location is stored at most once an hour (R2.8).
        RateLimiter::for('donor-api-location', fn(Request $request): Limit => Limit::perMinute(10)->by('location:' . $request->user()?->getAuthIdentifier()));

        // Turning location sharing on or off: one off-and-on every two seconds per donor, so a script cannot spam the toggle (B144). Withdrawing clears the hourly note, so this is what bounds a repeated toggle.
        RateLimiter::for('donor-api-location-toggle', fn(Request $request): Limit => Limit::perSecond(2, 2)->by('location-toggle:' . $request->user()?->getAuthIdentifier()));

        RateLimiter::for('donor-api', function (Request $request): array {
            $key = 'donor:' . $request->user()?->getAuthIdentifier();

            return [
                Limit::perSecond(20, 10)->by('burst:' . $key),
                Limit::perMinute(120)->by('minute:' . $key),
            ];
        });
    }

    /**
     * The custom user providers behind the app-admin and BSF-staff guards.
     *
     * Each resolves a login attempt to the `users` row behind a role-specific
     * account table, and scopes the lookup to non-suspended accounts so a
     * suspended admin or staff member cannot authenticate at all.
     */
    protected function registerRoleAccountProviders(): void
    {
        Auth::provider('app-admin', function ($app, array $config): RoleAccountUserProvider {
            return new RoleAccountUserProvider(
                $app['hash'],
                $config['model'],
                'appAdminAccount',
                fn(Builder $query): Builder => $query->where('suspended', false),
            );
        });

        Auth::provider('bsf-staff', function ($app, array $config): RoleAccountUserProvider {
            return new RoleAccountUserProvider(
                $app['hash'],
                $config['model'],
                'bsfStaffAccount',
                fn(Builder $query): Builder => $query->active(),
            );
        });

        // R2.1: a SUSPENDED donor account cannot sign in at all. A DEACTIVATED one can,
        // but is held on the reactivation page until they confirm (RequireDonorReactivation).
        // The constraint is the same shape as the two above — narrow to the
        // accounts allowed to authenticate — so a suspended donor is rejected at
        // credential time rather than being let in and bounced later.
        Auth::provider('donor', function ($app, array $config): RoleAccountUserProvider {
            return new RoleAccountUserProvider(
                $app['hash'],
                $config['model'],
                'donorAccount',
                fn(Builder $query): Builder => $query->whereIn('active_status', [DonorAccountStatus::Active, DonorAccountStatus::Deactivated]),
            );
        });
    }
}
