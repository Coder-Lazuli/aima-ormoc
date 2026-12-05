<?php

use App\Filament\Donor\Pages\BloodDrives;
use App\Filament\Donor\Pages\BloodRequestCard;
use App\Filament\FacilityMark;
use App\Models\BsfVerified;
use App\Services\BloodRequests\DonorRequestRead;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Livewire\Livewire;
use Tests\Support\DonorRequestTestSupport as RequestFixtures;

/*
| B99: a facility is shown as its mark - the logo in a rounded square, the initials when it has none or the file will
| not load - beside its name. One helper draws it in every Filament panel, so the three panels cannot disagree.
*/

it('draws the logo over the initials and the name beside them, and only the initials when there is no logo (R3.1, B99)', function (): void {
    $withLogo = BsfVerified::factory()->bloodBank()->create(['display_name' => 'Ormoc Test Bank', 'logo_img' => 'bsf/logos/test.png']);
    $without = BsfVerified::factory()->bloodBank()->create(['display_name' => 'Leyte Mobile Station', 'logo_img' => null]);

    $logoHtml = FacilityMark::of($withLogo)->toHtml();
    $plainHtml = FacilityMark::of($without)->toHtml();

    expect($logoHtml)->toContain('<img')
        ->toContain($withLogo->logoUrl)
        ->toContain('OT')
        ->toContain('Ormoc Test Bank')
        // A logo that will not load is dropped and the initials behind it show.
        ->toContain('onerror="this.remove()"')
        ->and($plainHtml)->not->toContain('<img')
        ->toContain('LM')
        ->toContain('Leyte Mobile Station');
});

it('escapes a facility\'s name wherever the mark is drawn (R3.1, B99)', function (): void {
    $facility = BsfVerified::factory()->bloodBank()->create(['display_name' => 'Evil <script>alert(1)</script> Bank', 'logo_img' => null]);

    expect(FacilityMark::of($facility)->toHtml())->not->toContain('<script>')->toContain('&lt;script&gt;');
});

it('draws the mark beside the requesting facility on the donor panel request card, and none for a facility that is not available (R7.4, B99)', function (): void {
    $support = RequestFixtures::support();
    $support->facility->forceFill(['logo_img' => 'bsf/logos/requester.png'])->saveQuietly();
    $request = RequestFixtures::publishedRequest($support);
    $donor = RequestFixtures::donor('O', 'POSITIVE');
    // The page's own read, which keeps a request whose facility has since been suspended (a donor may still open it).
    $read = app(DonorRequestRead::class);
    $card = fn (): array => $read->card($read->query()->find($request->id));

    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $this->actingAs($donor, 'donor');
    $page = Livewire::test(BloodDrives::class);
    $html = fn (array $entry) => $this->blade('{{ $schema }}', ['schema' => Schema::make($page->instance())->components([BloodRequestCard::make($entry)])]);

    $open = $card();
    expect($open['requesting_facility_logo_url'])->toBe($support->facility->logoUrl)
        ->and($open['requesting_facility_initials'])->toBe($support->facility->initials());
    $html($open)->assertSee($support->facility->logoUrl, false);

    // Suspended: the name is withheld, so the logo and the initials are too.
    $support->facility->newQuery()->whereKey($support->facility->id)->update(['status' => 'SUSPENDED']);
    $withheld = $card();
    expect($withheld['requesting_facility'])->toBe('Requesting facility unavailable')
        ->and($withheld['requesting_facility_logo_url'])->toBeNull()
        ->and($withheld['requesting_facility_initials'])->toBeNull();
    $html($withheld)->assertDontSee($support->facility->logoUrl, false);
});
