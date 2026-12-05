<?php

use App\Models\BsfContact;
use App\Models\BsfVerified;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

it('carries each facility\'s logo and initials on its card and on its page, null and initials when it has no logo (R3.1, B99)', function (): void {
    $logo = BsfVerified::factory()->bloodBank()->create(['display_name' => 'Alpha Logo Bank', 'logo_img' => 'bsf/logos/alpha.png']);
    $plain = BsfVerified::factory()->bloodStation()->create(['display_name' => 'Beta Plain Station', 'logo_img' => null]);

    $this->get('/facilities')->assertInertia(fn (Assert $page) => $page
        ->where('facilities.0.logo_url', $logo->logoUrl)
        ->where('facilities.0.initials', 'AL')
        ->where('facilities.1.logo_url', null)
        ->where('facilities.1.initials', 'BP'));
    $this->get('/facilities/'.$logo->slug)->assertInertia(fn (Assert $page) => $page
        ->where('facility.logo_url', $logo->logoUrl)
        ->where('facility.initials', 'AL'));
});

it('shares visit hours and only a verified public phone on facility cards', function (string $path): void {
    $this->travelTo(Carbon::parse('2026-10-18T16:30:00Z'));
    $bank = BsfVerified::factory()->bloodBank()->create([
        'display_name' => 'Alpha Card Bank',
        'work_days_and_hrs' => [['day' => 'Monday', 'is_24h' => true]],
        'donation_days_and_hrs' => [['day' => 'Monday', 'open' => '08:30:00', 'close' => '16:00:00']],
    ]);
    $station = BsfVerified::factory()->bloodStation()->create([
        'display_name' => 'Beta Card Station',
        'work_days_and_hrs' => [['day' => 'Monday', 'is_24h' => true]],
    ]);
    BsfContact::factory()->for($bank, 'facility')->create(['kind' => 'PHONE_NUMBER', 'contact' => '+639171234567']);
    BsfContact::factory()->for($bank, 'facility')->create(['kind' => 'PHONE_NUMBER', 'contact' => '+639170000001', 'verified_at' => null]);
    BsfContact::factory()->for($bank, 'facility')->create(['kind' => 'EMAIL', 'contact' => 'email-not-needed-on-card@example.org']);
    $removed = BsfContact::factory()->for($station, 'facility')->create(['kind' => 'PHONE_NUMBER', 'contact' => '+639170000002']);
    $removed->delete();
    $hidden = BsfVerified::factory()->suspended()->create(['display_name' => 'PRIVATE_HIDDEN_CARD_FACILITY']);
    BsfContact::factory()->for($hidden, 'facility')->create(['kind' => 'PHONE_NUMBER', 'contact' => '+639170000003']);

    $response = $this->get($path);

    $response->assertInertia(fn (Assert $page) => $page
        ->has('facilities', 2)
        ->where('facilities.0.name', 'Alpha Card Bank')
        ->where('facilities.0.hours_today', '8:30 AM – 4:00 PM')
        ->where('facilities.0.phone_number', '+639171234567')
        ->where('facilities.1.name', 'Beta Card Station')
        ->where('facilities.1.hours_today', '24 hours')
        ->where('facilities.1.phone_number', null));
    $response->assertDontSee('+639170000001')
        ->assertDontSee('+639170000002')
        ->assertDontSee('+639170000003')
        ->assertDontSee('email-not-needed-on-card@example.org')
        ->assertDontSee('PRIVATE_HIDDEN_CARD_FACILITY');
})->with(['homepage' => '/', 'directory' => '/facilities']);

it('summarizes the published schedule for the Philippine date', function (?array $schedule, string $expected): void {
    $this->travelTo(Carbon::parse('2026-10-18T16:30:00Z'));
    BsfVerified::factory()->bloodBank()->create([
        'work_days_and_hrs' => [['day' => 'Monday', 'is_24h' => true]],
        'donation_days_and_hrs' => $schedule,
    ]);

    $this->get('/facilities')->assertInertia(fn (Assert $page) => $page
        ->where('facilities.0.hours_today', $expected));
})->with([
    'missing donation hours never fall back to operating hours' => [null, 'Hours not listed'],
    'empty schedule' => [[], 'Hours not listed'],
    'no session today' => [[['day' => 'Tuesday', 'is_24h' => true]], 'Not scheduled today'],
    '24-hour session' => [[['day' => 'Monday', 'is_24h' => true]], '24 hours'],
    'overnight session labels the following day' => [
        [['day' => 'Monday', 'open' => '22:00:00', 'close' => '02:00:00']],
        '10:00 PM – 2:00 AM (next day)',
    ],
    'overnight session continuing from yesterday' => [
        [['day' => 'Sunday', 'open' => '22:00:00', 'close' => '02:00:00']],
        'Until 2:00 AM (from Sunday)',
    ],
    'continuing session and today session' => [
        [
            ['day' => 'Sunday', 'open' => '22:00:00', 'close' => '02:00:00'],
            ['day' => 'Monday', 'open' => '08:00:00', 'close' => '17:00:00'],
        ],
        'Until 2:00 AM (from Sunday); 8:00 AM – 5:00 PM',
    ],
    'incomplete hours stay unknown' => [[['day' => 'Monday', 'open' => '08:00:00']], 'Hours not listed'],
]);
