<?php

use App\Filament\Resources\Audit\AuditResource;
use App\Filament\Widgets\AuditComplianceStatsWidget;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
});

it('summarizes the last seven days of audit events, today, security and privacy, and leaves older ones out', function (): void {
    Carbon::setTestNow(Carbon::create(2026, 9, 10, 12, 0, 0));

    try {
        $security = AuditActionType::query()->where('code', 'PASSWORD_CHANGED')->firstOrFail();
        $securityOther = AuditActionType::query()->where('code', 'PASSWORD_RESET_COMPLETED')->firstOrFail();
        $privacy = AuditActionType::query()->where('code', 'LIVE_TRACKING_CONSENT_WITHDRAWN')->firstOrFail();
        $facility = AuditActionType::query()->where('code', 'FACILITY_CREATED')->firstOrFail();

        Audit::create(['action_id' => $security->id, 'created_at' => now()]);
        Audit::create(['action_id' => $securityOther->id, 'created_at' => now()->subDay()]);
        Audit::create(['action_id' => $privacy->id, 'created_at' => now()]);
        // Older than the week: in none of the counts.
        Audit::create(['action_id' => $security->id, 'created_at' => now()->subDays(8)]);
        Audit::create(['action_id' => $facility->id, 'created_at' => now()->subDays(40)]);

        $stats = (new ReflectionMethod(AuditComplianceStatsWidget::class, 'getDetails'))->invoke(new AuditComplianceStatsWidget);

        expect(array_map(static fn ($stat): mixed => $stat->getValue(), $stats))
            ->toBe([3, 2, 2, 1]);
    } finally {
        Carbon::setTestNow();
    }
});

it('renders linked audit details including zero counts', function (): void {
    $this->actingAs(User::factory()->withAppAdmin()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->travelTo(Carbon::create(2026, 9, 10, 12));

    $widget = Livewire::test(AuditComplianceStatsWidget::class)
        ->assertSeeHtml('fi-fdw-details')
        ->assertSee('Events, last 7 days')
        ->assertSee('Events today')
        ->assertSee('Security events')
        ->assertSee('Privacy events')
        ->assertSee('Recorded events in the last 7 days.')
        ->assertSee('See more')
        ->assertSeeHtml('aria-label="Browse audit events"')
        ->assertSeeHtml('href="'.e(AuditResource::getUrl('index')).'"')
        ->assertDontSee('Consent withdrawn')
        ->assertDontSeeHtml('fi-badge');

    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="UTF-8">'.$widget->html());
    $xpath = new DOMXPath($document);
    $labels = $xpath->query('//dt');
    expect($labels->length)->toBe(4);
    expect(array_map(fn (int $index): string => trim($labels->item($index)->textContent), range(0, 3)))
        ->toBe(['Events, last 7 days', 'Events today', 'Security events', 'Privacy events']);
    expect($xpath->query('//dd//a[@href]')->length)->toBe(4);

    $details = (new ReflectionMethod(AuditComplianceStatsWidget::class, 'getDetails'))->invoke($widget->instance());

    foreach ($details as $index => $detail) {
        expect($detail->getValue())->toBe(0);
        parse_str(parse_url($detail->getUrl(), PHP_URL_QUERY), $query);
        expect($query['filters']['created_at']['created_from'])->toBe(match ($index) {
            1 => '2026-09-10',
            default => '2026-09-04',
        });
        $widget->assertSeeHtml('href="'.e($detail->getUrl()).'"');
    }

    expect($details[2]->getUrl())->toContain('security');
    expect($details[3]->getUrl())->toContain('privacy');
});
