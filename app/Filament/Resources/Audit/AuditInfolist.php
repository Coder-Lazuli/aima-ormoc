<?php

namespace App\Filament\Resources\Audit;

use App\Actions\UnmaskAuditAction;
use App\Models\Audit;
use App\Support\AuditMasking;
use App\Support\Label;
use App\Support\When;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class AuditInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(['default' => 1, 'xl' => 3])
                    ->columnSpanFull()
                    ->schema([
                        Section::make('Event details')
                            ->columnSpan(['xl' => 2])
                            ->afterHeader([
                                TextEntry::make('action.category')
                                    ->hiddenLabel()
                                    ->badge()
                                    ->color('gray')
                                    ->placeholder('Not recorded'),
                            ])
                            ->schema([
                                TextEntry::make('description')
                                    ->hiddenLabel()
                                    ->state(fn (Audit $record): ?string => AuditMasking::descriptionFor($record, Filament::auth()->user()))
                                    ->formatStateUsing(fn (?string $state): HtmlString => self::multilineText($state))
                                    ->placeholder('No description recorded.')
                                    ->visible(fn (Audit $record): bool => ! self::isMasked($record)),
                                Callout::make('Description and details are masked')
                                    ->key('masked_evidence')
                                    ->icon(Heroicon::OutlinedLockClosed)
                                    ->color('gray')
                                    ->description('This event may contain personal information. Its description and details are hidden to protect the person concerned. App administrators may unmask them for 15 minutes by providing a justification; every other app administrator is notified.')
                                    ->actions([self::unmaskAction()])
                                    ->visible(fn (Audit $record): bool => self::isMasked($record)),
                                Grid::make(1)
                                    ->visible(fn (Audit $record): bool => ! self::isMasked($record))
                                    ->schema([
                                        RepeatableEntry::make('changes')
                                            ->label('Changes')
                                            ->state(fn (Audit $record): array => self::changes($record))
                                            ->visible(fn (Audit $record): bool => self::changes($record) !== [])
                                            ->table([
                                                TableColumn::make('Field')->width('20%'),
                                                TableColumn::make('Before')->width('40%'),
                                                TableColumn::make('After')->width('40%'),
                                            ])
                                            ->schema([
                                                TextEntry::make('field')->formatStateUsing(fn (string $state): string => $state),
                                                TextEntry::make('before')->formatStateUsing(fn (string $state): HtmlString => self::multilineText($state)),
                                                TextEntry::make('after')->formatStateUsing(fn (string $state): HtmlString => self::multilineText($state)),
                                            ]),
                                        RepeatableEntry::make('remaining_details')
                                            ->label('Details')
                                            ->state(fn (Audit $record): array => self::detailRows($record))
                                            ->visible(fn (Audit $record): bool => self::remainingDetails($record) !== [])
                                            ->table([
                                                TableColumn::make('Field')->width('30%'),
                                                TableColumn::make('Value')->width('70%'),
                                            ])
                                            ->schema([
                                                TextEntry::make('label')->formatStateUsing(fn (string $state): string => $state),
                                                TextEntry::make('value')->formatStateUsing(fn (string $state): HtmlString => self::multilineText($state)),
                                            ]),
                                    ]),
                            ]),
                        Section::make('Context')->schema([
                            TextEntry::make('subject')
                                ->label('Subject')
                                ->state(fn (Audit $record): string => $record->subjectSummary())
                                ->url(fn (Audit $record): ?string => AuditLinks::subject($record, Filament::auth()->user()))
                                ->placeholder('—'),
                            TextEntry::make('actor.name')->label('Actor')
                                ->state(fn (Audit $record): string => $record->is_system ? 'System' : ($record->actor?->name ?? 'Actor unavailable'))
                                ->url(fn (Audit $record): ?string => $record->is_system ? null : AuditLinks::actor($record, Filament::auth()->user())),
                            TextEntry::make('actor_role')
                                ->label('Actor role')
                                ->badge()
                                ->placeholder('Not recorded'),
                            IconEntry::make('is_system')
                                ->label('System-triggered')
                                ->boolean(),
                        ]),
                    ]),
            ]);
    }

    public static function subheading(Audit $record): HtmlString
    {
        $parts = array_filter([
            e(Label::of($record->action?->code) ?? 'Audit event'),
            $record->is_system ? 'System' : null,
        ]);

        if ($record->created_at !== null) {
            $timestamp = $record->created_at->copy()->timezone(config('app.timezone'));
            $parts[] = '<time datetime="'.e($timestamp->toIso8601String()).'" title="'.e(When::full($timestamp).' · '.config('app.timezone')).'">'.e(When::moment($timestamp)).'</time>';
        }

        return new HtmlString(implode(' · ', $parts));
    }

    public static function unmaskAction(): Action
    {
        return Action::make('unmask')
            ->label('Unmask audit log')
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->button()
            // ->outlined()
            ->modalHeading('Unmask this audit event?')
            ->modalDescription('The unmasked view stays available for 15 minutes. Every other app administrator is notified when you unmask it.')
            ->schema([
                Textarea::make('justification')->label('Justification')
                    ->helperText('Reference the case or action context — do not restate the masked personal information itself.')
                    ->rows(3)->required(),
            ])
            ->visible(fn (Audit $record): bool => Filament::getCurrentPanel()?->getId() === 'admin'
                && Filament::auth()->user()?->appAdminAccount !== null && self::isMasked($record))
            ->action(function (array $data, Audit $record): void {
                app(UnmaskAuditAction::class)->handle(audit: $record, justification: $data['justification']);
            })
            ->successNotificationTitle('Audit event unmasked for 15 minutes');
    }

    private static function isMasked(Audit $record): bool
    {
        return AuditMasking::shouldMask($record, Filament::auth()->user());
    }

    /** @return list<array{field: string, before: string, after: string}> */
    private static function changes(Audit $record): array
    {
        if (self::isMasked($record)) {
            return [];
        }

        $rows = [];
        foreach ((array) ($record->details['changes'] ?? []) as $field => $change) {
            $pair = self::changePair($change);
            if ($pair !== null) {
                $rows[] = ['field' => Str::headline((string) $field), 'before' => self::value($pair[0]), 'after' => self::value($pair[1])];
            }
        }

        return $rows;
    }

    /** @return array{0: mixed, 1: mixed}|null */
    private static function changePair(mixed $change): ?array
    {
        if (! is_array($change) || count($change) !== 2) {
            return null;
        }
        foreach ([['old', 'new'], ['from', 'to'], [0, 1]] as [$before, $after]) {
            if (array_key_exists($before, $change) && array_key_exists($after, $change)) {
                return [$change[$before], $change[$after]];
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private static function remainingDetails(Audit $record): array
    {
        if (self::isMasked($record)) {
            return [];
        }
        $details = $record->details ?? [];
        if (isset($details['changes']) && is_array($details['changes'])) {
            $details['changes'] = array_filter($details['changes'], fn (mixed $change): bool => self::changePair($change) === null);
            if ($details['changes'] === []) {
                unset($details['changes']);
            }
        }

        return array_map(fn (mixed $value): string => self::value($value), $details);
    }

    /** @return list<array{label: string, value: string}> */
    private static function detailRows(Audit $record): array
    {
        $details = [];

        foreach (self::remainingDetails($record) as $key => $value) {
            $details[] = ['label' => $key === 'audit_id' ? 'Audit ID' : Str::headline((string) $key), 'value' => $value];
        }

        return $details;
    }

    private static function multilineText(?string $state): HtmlString
    {
        return new HtmlString(nl2br(e($state ?? '')));
    }

    private static function value(mixed $value): string
    {
        if (is_array($value) && $value !== [] && array_is_list($value) && array_all($value, fn (mixed $item): bool => is_scalar($item) || $item === null)) {
            return implode(', ', array_map(fn (mixed $item): string => self::value($item), $value));
        }

        return is_string($value) && $value !== '' ? $value : json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
