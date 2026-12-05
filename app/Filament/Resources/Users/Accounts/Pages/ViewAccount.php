<?php

namespace App\Filament\Resources\Users\Accounts\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\ManagesAccountPage;
use App\Filament\Resources\Audit\AuditResource;
use App\Filament\Resources\Users\Accounts\AccountActions;
use App\Filament\Resources\Users\Accounts\AccountResource;
use App\Models\Profile;
use App\Services\Access\GrantableAccess;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

class ViewAccount extends ViewRecord
{
    use HasGroupedBreadcrumbs;
    use ManagesAccountPage;

    protected static string $resource = AccountResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecordTitle();
    }

    protected function getHeaderActions(): array
    {
        return [
            AccountActions::editProfile(),
            ActionGroup::make([
                AccountActions::addAccess(),
                AccountActions::registerAccount(CreateAccount::class),
                AccountActions::sendLink(),
                $this->auditTrailAction(),
                AccountActions::unblockProfile(),
                AccountActions::blockProfile(),
            ])
                ->label('More actions')
                ->icon(Heroicon::EllipsisVertical)
                ->iconButton()
                ->color('gray')
                ->tooltip('More actions'),
        ];
    }

    /** B86, R7.2: an app administrator opens the Audit log narrowed to this person. */
    private function auditTrailAction(): Action
    {
        return Action::make('auditTrail')
            ->label('View audit trail')
            ->icon(Heroicon::OutlinedClipboardDocumentList)
            ->color('gray')
            ->visible(fn (Profile $record): bool => $record->user !== null
                && app(GrantableAccess::class)->isActiveAppAdmin(Filament::auth()->user()))
            ->url(fn (Profile $record): string => AuditResource::getUrl('index', ['filters' => ['person' => ['user' => $record->user->getKey()]]]));
    }
}
