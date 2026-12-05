<?php

use App\Filament\Donor\Pages\Help;
use App\Models\Donor;
use App\Support\Help\DonorHelpContent;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\DonorRequestTestSupport as RequestFixtures;

/*
| The FAQ and the donation guide are one file, shared by the guest pages, the donor panel's Help page and the donor
| API. These tests protect what the three rely on: that the file is well formed, that what it says about the
| interval is the interval eligibility uses (R6.3), and that every surface serves the same questions. The medical
| wording is not frozen here: it is under review (docs/agent-generated/help-content-review.md).
*/

it('is well formed: unique question ids, every question in a known topic, every step in a phase (R6.3)', function (): void {
    $help = app(DonorHelpContent::class);
    $ids = array_column($help->faqs(), 'id');

    expect($ids)->toBe(array_values(array_unique($ids)))
        ->and(collect($help->faqs())->every(fn (array $faq): bool => in_array($faq['category'], $help->faqCategories(), true)
            && $faq['question'] !== '' && $faq['answer'] !== ''))->toBeTrue()
        ->and($help->steps())->not->toBeEmpty()
        ->and($help->phases())->not->toBeEmpty()
        ->and($help->requirements())->not->toBeEmpty()
        ->and($help->notice())->not->toBe('');
});

it('states the interval between donations that eligibility actually uses, so the help cannot drift from the rule (R6.3)', function (): void {
    $days = Donor::DONATION_INTERVAL_DAYS;
    $help = app(DonorHelpContent::class);

    $interval = collect($help->requirements())->firstWhere('title', 'Donation Interval');
    $faq = collect($help->faqs())->firstWhere('question', 'How often can I donate blood?');

    expect($interval['description'])->toContain("{$days} days")
        ->and($faq['answer'])->toContain("{$days} days");
});

it('serves the same content to the donor API, without a sign-in (R6.3)', function (): void {
    $help = app(DonorHelpContent::class);

    $response = $this->getJson('/api/v1/help')->assertOk();

    expect(array_column($response->json('faqs'), 'id'))->toBe(array_column($help->faqs(), 'id'))
        ->and($response->json('categories'))->toBe($help->faqCategories())
        ->and($response->json('notice'))->toBe($help->notice())
        ->and(array_column($response->json('steps'), 'step'))->toBe(array_column($help->steps(), 'step'))
        ->and(array_column($response->json('requirements'), 'title'))->toBe(array_column($help->requirements(), 'title'));
});

it('shows a signed-in donor the same questions on the Help page (R6.3)', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $this->actingAs(RequestFixtures::donor('O'), 'donor');

    $page = Livewire::test(Help::class)->assertOk();

    foreach (app(DonorHelpContent::class)->faqs() as $faq) {
        $page->assertSee($faq['question']);
    }
    $page->assertSee(app(DonorHelpContent::class)->notice());
});
