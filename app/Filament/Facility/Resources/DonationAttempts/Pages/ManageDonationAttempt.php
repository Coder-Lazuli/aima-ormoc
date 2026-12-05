<?php

namespace App\Filament\Facility\Resources\DonationAttempts\Pages;

use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;

/**
 * The old "Run donation" wizard's address. The attempt is worked from its own page now
 * (`ViewDonationAttempt`), so this only sends a link or bookmark there.
 */
class ManageDonationAttempt extends Page
{
    use InteractsWithRecord;

    protected static string $resource = DonationAttemptResource::class;

    protected static bool $shouldRegisterNavigation = false;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        abort_unless(static::getResource()::canView($this->getRecord()), 403);

        $this->redirect(DonationAttemptResource::getUrl('view', ['record' => $this->getRecord()]));
    }
}
