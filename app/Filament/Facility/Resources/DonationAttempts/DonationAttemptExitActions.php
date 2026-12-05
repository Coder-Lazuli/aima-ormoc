<?php

namespace App\Filament\Facility\Resources\DonationAttempts;

use App\Actions\RecordDonationStageAction;
use App\Enums\DonationAction;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Support\DeferralPeriod;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;

/**
 * R4.1's ways out of the pipeline, shared by both surfaces that offer them: the
 * donations queue and the attempt's page.
 *
 * Only the field schemas and the write live here. Each surface keeps its own
 * `Action` wrapper because a table row action and a page header action receive
 * the attempt differently — a table injects `$record`, a page reads its own — and
 * because a page action has to be a public `<name>Action()` method for Filament
 * to resolve it by name. Sharing the parts that would otherwise drift (the same
 * four fields, the same domain call, the same version read) is what matters; the
 * wrapper is two lines each.
 */
final class DonationAttemptExitActions
{
    /**
     * Severity as a choice of three (temporary by default), and for a temporary deferral how
     * long: a number and days, weeks, months or years. The length is hidden in the browser for a
     * lasting deferral, with no request; the server requires it only for a temporary one.
     *
     * @return array<Component>
     */
    public static function deferSchema(?\Closure $active = null): array
    {
        // `$active`: when the schema sits beside another result (the record form's Failed side), its
        // boxes are required only while that result is chosen.
        $active ??= fn (): bool => true;

        return [
            Radio::make('severity')
                ->label('Severity')
                ->options([
                    'TEMPORARY' => 'Temporary',
                    'INDEFINITE' => 'Indefinite',
                    'PERMANENT' => 'Permanent',
                ])
                ->default('TEMPORARY')
                ->helperText('Other blood banks see that the donor is deferred, and until when for a temporary one. They never see the severity, this facility\'s name, the time or the outcome notes. The donor\'s own app names this facility.')
                // The three side by side; they wrap on a narrow screen.
                ->inline()
                ->inlineLabel(false)
                ->required($active),
            Group::make([
                TextInput::make('amount')
                    ->label('Defer for')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->default(3)
                    ->required(fn (Get $get): bool => $active($get) && $get('severity') === 'TEMPORARY'),
                Select::make('unit')
                    ->label('Unit')
                    ->options(DeferralPeriod::UNITS)
                    ->default('months')
                    // A unit is always chosen: no "Select an option" row above the four.
                    ->selectablePlaceholder(false)
                    ->required(fn (Get $get): bool => $active($get) && $get('severity') === 'TEMPORARY'),
            ])
                ->columns(2)
                // Filament's own client-side visibility: the browser shows the group for a
                // temporary deferral only, with no request, and the cell it sits in takes no space
                // when hidden, so the notes sit directly under the severity.
                ->visibleJs("\$get('severity') === 'TEMPORARY'"),
            Textarea::make('outcome_notes')
                ->label('Outcome notes')
                ->required($active),
        ];
    }

    /**
     * @return array<Component>
     */
    public static function cancelSchema(): array
    {
        return [
            Textarea::make('outcome_notes')
                ->label('Outcome notes')
                ->required(),
        ];
    }

    /**
     * R4.1: the write itself, so both surfaces land on the same transaction,
     * the same OCC version read and the same actor resolution.
     *
     * The version is read at call time rather than captured when the form was
     * rendered, which is what makes a stale page fail its check instead of
     * overwriting a concurrent write.
     */
    public static function commit(DonationAttempt $attempt, DonationAction $action, array $data, ?CarbonInterface $occurredAt = null): DonationAttempt
    {
        return app(RecordDonationStageAction::class)->handle(
            attempt: $attempt,
            action: $action,
            data: $data,
            actor: self::actor(),
            baseVersion: $attempt->version,
            occurredAt: $occurredAt,
        );
    }

    public static function actor(): BsfStaffAccount
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        if ($staff === null) {
            throw new \LogicException('No BSF staff account is available for the current user.');
        }

        return $staff;
    }
}
