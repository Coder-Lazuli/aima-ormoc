<?php

namespace App\Filament\Donor\Pages\DonorProfile;

use App\Filament\Donor\Clusters\DonorProfileCluster;
use App\Filament\Donor\Widgets\DonorDonationSummary;
use App\Models\User;
use App\Support\MarkedQrCode;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;

/**
 * Overview: donor code and donation summary.
 *
 * First member of the donor profile cluster, so the cluster sidebar entry
 * and the donor user menu land here. Full visit history lives on the
 * dedicated History page; the summary aggregates reuse DonorSelfServiceRead.
 */
class Overview extends Page
{
    protected static ?string $cluster = DonorProfileCluster::class;

    protected static ?string $title = 'Overview';

    protected static ?string $navigationLabel = 'Overview';

    protected static ?int $navigationSort = 1;

    public function content(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Grid::make(['default' => 1, 'lg' => 2])->schema([
                $this->donorCodeSection(),
                Grid::make(1)->schema([
                    Livewire::make(DonorDonationSummary::class)->key('donation-summary'),
                    Text::make('Staff will check that you can donate when you arrive.')
                        ->size(TextSize::Small),
                ]),
            ]),
        ]);
    }

    private function donorCodeSection(): Section
    {
        return Section::make()
            ->heading('Your donor code')
            ->key('donor-code')
            ->description('Show this code to staff when you arrive.')
            ->afterHeader([
                Action::make('downloadQr')
                    ->label('Download QR')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->iconButton()
                    ->color('gray')
                    ->disabled()
                    ->tooltip('Coming soon'),
            ])
            ->schema([
                View::make('filament.donor.partials.donor-qr')
                    ->viewData([
                        'qr' => $this->donorQrCodeSvg(),
                        'name' => (string) $this->user()->name,
                        'donorId' => (string) ($this->user()->donorAccount?->id ?? '—'),
                    ])
                    ->key('donorCodeQr'),
            ]);
    }

    private function donorQrCodeSvg(): string
    {
        $code = (string) $this->user()->donorAccount?->id;

        if ($code === '') {
            return '';
        }

        return MarkedQrCode::svg($code);
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
