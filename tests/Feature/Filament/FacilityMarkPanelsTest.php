<?php

use App\Enums\BsfKind;
use App\Filament\FacilityMark;
use App\Filament\Forms\Components\FacilityPicker;
use App\Filament\Resources\BloodServiceFacilities\Decommissioned\Pages\ListBsfDecommissioned;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\ListBsfVerified;
use App\Models\BloodServiceFacility;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;

/*
| B99, the staff panels: a facility is shown as its mark beside its name where a table or page is about it. The helper's
| own rules first, then the admin lists and the facility picker, which are the places that draw it from a list of
| facilities rather than from one record.
*/

// --- The helper ---

it('draws the mark beside the text a cell already shows, and leaves the cell alone when there is no facility or no text (R3.1, B99)', function (): void {
    $facility = BsfVerified::factory()->bloodBank()->create(['display_name' => 'Ormoc Test Bank', 'logo_img' => 'bsf/logos/test.png']);
    $record = new class($facility) extends Model
    {
        public function __construct(public $host = null) {}
    };
    $cell = FacilityMark::cell('host');

    $drawn = $cell('Ormoc Test Bank', $record);

    expect($drawn->toHtml())->toContain($facility->logoUrl)->toContain('OT')->toContain('Ormoc Test Bank')
        ->and($cell(null, $record))->toBeNull()
        ->and($cell('', $record))->toBe('')
        ->and($cell('Some text', new class extends Model {}))->toBe('Some text')
        ->and(FacilityMark::cell(fn () => null)('Some text', $record))->toBe('Some text');
});

it('keeps the text a cell shows, and escapes it, when the mark is drawn beside it (R3.1, B99)', function (): void {
    $facility = BsfVerified::factory()->bloodBank()->create(['display_name' => 'Short Name', 'logo_img' => null]);

    $html = FacilityMark::cell(fn ($record) => $record)('Full <b>legal</b> name', $facility)->toHtml();

    expect($html)->toContain('Full &lt;b&gt;legal&lt;/b&gt; name')->not->toContain('<b>legal')
        // The initials are the facility's own, not made from the longer text the column shows.
        ->toContain('SN')->not->toContain('<img');
});

it('draws an unverified facility as its initials, since it has no logo (R3.2, B99)', function (): void {
    $this->actingAs(User::factory()->withAppAdmin()->create());
    $outside = BloodServiceFacility::create(['full_name' => 'Albuera Rural Health Unit', 'display_name' => 'Albuera RHU']);
    BsfUnverified::create(['bsf_id' => $outside->id]);

    $html = FacilityMark::of($outside->fresh())->toHtml();

    expect($html)->toContain('AR')->toContain('Albuera RHU')->not->toContain('<img');
});

// --- The admin lists ---

it('shows the mark beside each facility on the admin Verified and Decommissioned lists (R3.1, B99)', function (): void {
    $this->actingAs(User::factory()->withAppAdmin()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $active = BsfVerified::factory()->bloodBank()->create(['display_name' => 'Mark Bank', 'logo_img' => 'bsf/logos/mark.png']);
    $gone = BsfVerified::factory()->create(['display_name' => 'Gone Bank', 'status' => 'DECOMMISSIONED', 'logo_img' => 'bsf/logos/gone.png']);

    Livewire::test(ListBsfVerified::class)
        ->assertCanSeeTableRecords([$active])
        ->assertSeeHtml($active->logoUrl);
    Livewire::test(ListBsfDecommissioned::class)
        ->assertCanSeeTableRecords([$gone])
        ->assertSeeHtml($gone->logoUrl);
});

// --- The facility picker ---

it('offers each facility in the picker as its mark and name, with "(unverified)" after one with no record (R3.2, B99)', function (): void {
    $verified = BsfVerified::factory()->bloodBank()->create(['display_name' => 'Picker Bank', 'logo_img' => 'bsf/logos/picker.png', 'kind' => BsfKind::BloodBank->value]);
    $this->actingAs(User::factory()->withAppAdmin()->create());
    $outside = BloodServiceFacility::create(['full_name' => 'Outside Clinic', 'display_name' => 'Outside Clinic']);
    BsfUnverified::create(['bsf_id' => $outside->id]);

    $options = FacilityPicker::make()->getOptions();

    expect($options[$verified->bsf_id])->toContain($verified->logoUrl)->toContain('Picker Bank')->not->toContain('(unverified)')
        ->and($options[$outside->id])->toContain('Outside Clinic')->toContain('(unverified)')->not->toContain('<img');
});
