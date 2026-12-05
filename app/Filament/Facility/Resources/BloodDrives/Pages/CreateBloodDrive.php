<?php

namespace App\Filament\Facility\Resources\BloodDrives\Pages;

use App\Actions\CreateBloodDriveAction;
use App\Filament\Concerns\AutosavesFormDraft;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Forms\BloodDriveSchedulePickers;
use App\Filament\Forms\Components\LocationPicker;
use App\Filament\Forms\OrganizationPartnersInput;
use App\Models\BloodDrive;
use App\Models\BsfVerified;
use App\Support\PublicFileUrl;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * R5.3 — hosting a drive.
 *
 * Routed through `CreateBloodDriveAction` rather than writing the model here, so
 * that the `CREATED` timeline entry (R5.3-TAC5) and the ADMINISTRATOR gate
 * (EX2) happen exactly as they do for every other caller. A Filament create
 * page that wrote the row itself would produce a drive with no history.
 *
 * `headed_by_verified_bsf` and `created_by` are not form fields: the host is the
 * signed-in facility and the creator is the signed-in administrator, so offering
 * either as a choice would let a drive be attributed to somewhere it is not.
 *
 * R8.4 (drafted, B183): the form keeps its draft by itself (AutosavesFormDraft): the schedule, the venue and the partners' names.
 */
class CreateBloodDrive extends CreateRecord
{
    use AutosavesFormDraft;
    use HasGroupedBreadcrumbs;

    protected static string $resource = BloodDriveResource::class;

    // One drive is created at a time; the next step is the drive's own page.
    protected static bool $canCreateAnother = false;

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            self::bannerUpload(),
            ...BloodDriveSchedulePickers::make(forNewDrive: true),
            // R3.6: a drive's venue is set with the same map picker as a
            // facility's, so the pin, its coordinates and the geocoded address
            // behave identically on both. The picker owns the latitude and
            // writes the other two through the page state; there is deliberately
            // no barangay select, because the reference row is derived from the
            // pin rather than chosen.
            LocationPicker::make('venue_latitude')
                ->label('Venue')
                ->longitudeField('venue_longitude')
                ->addressField('complete_address')
                // The venue name starts as the address up to its first comma, until staff type their own.
                ->nameField('venue_name')
                // The map takes the form's whole width, not one of its two columns.
                ->columnSpanFull()
                ->required(),
            Hidden::make('venue_longitude')
                ->required(),
            TextInput::make('venue_name')
                ->label('Venue name')
                ->required()
                ->maxLength(255)
                ->helperText('What donors are told, e.g. "Ormoc City Hall".'),
            TextInput::make('complete_address')
                ->label('Complete address')
                ->helperText('Prefilled from the map search; edit it freely if the result is wrong or missing.')
                ->required()
                ->maxLength(255),
            // R5.3-EX4: organization partners are names only. No account, no
            // accept/decline state, so there is no relationship to select and
            // nothing to resolve.
            OrganizationPartnersInput::make('organization_partners')
                ->columnSpanFull(),
        ]);
    }

    protected function draftForm(): string
    {
        return 'create-blood-drive';
    }

    /** @return list<string> */
    protected function draftFields(): array
    {
        return ['start', 'end', 'venue_latitude', 'venue_longitude', 'venue_name', 'complete_address', 'organization_partners'];
    }

    /** A start that has passed is not restored, nor the end that went with it: a drive is never recorded after the fact. */
    protected function cleanDraft(): ?string
    {
        $start = $this->data['start'] ?? null;

        if (blank($start) || ! Carbon::parse($start)->lt(now()->startOfMinute())) {
            return null;
        }

        $this->data['start'] = null;
        $this->data['end'] = null;

        return 'The start and end times in your draft have passed: give them again.';
    }

    /** The optional cover photo donors see on the web and in the mobile app. */
    public static function bannerUpload(): FileUpload
    {
        return FileUpload::make('banner_path')
            ->label('Blood drive banner')
            ->image()
            ->imagePreviewHeight('200')
            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
            ->maxSize(5120)
            ->helperText('Optional. PNG, JPG, or WebP, up to 5 MB. A wide image, about 1200 x 630, works best: it is also the picture a shared link shows.')
            ->disk('public')
            ->directory('blood-drives/banners')
            ->visibility('public')
            ->getUploadedFileUsing(function (FileUpload $component, string $file, string|array|null $storedFileNames): ?array {
                $info = $component->getUploadedFile($file, $storedFileNames);

                return $info === null ? null : [...$info, 'url' => PublicFileUrl::forRequest((string) $info['url'])];
            })
            ->columnSpanFull();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): BloodDrive
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        if ($staff === null) {
            throw new \LogicException('No BSF staff account is available for the current user.');
        }

        $host = Filament::getTenant();

        if (! $host instanceof BsfVerified) {
            throw new \LogicException('No tenant facility is resolved for this request.');
        }

        try {
            return app(CreateBloodDriveAction::class)->handle($host, $data, $staff);
        } catch (AuthorizationException $exception) {
            // The policy already hides the create button from anyone who would
            // fail here, so this is only reachable on a page rendered before a
            // role change. Reported rather than swallowed: a silent no-op here
            // would look like the create had worked.
            Notification::make()
                ->danger()
                ->title('Unable to create this drive')
                ->body('Only an administrator of this facility can host a blood drive.')
                ->send();

            $this->halt();
        } catch (ValidationException $exception) {
            Notification::make()
                ->danger()
                ->title('Unable to create this drive')
                ->body(collect($exception->errors())->flatten()->first())
                ->send();

            $this->halt();
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }
}
