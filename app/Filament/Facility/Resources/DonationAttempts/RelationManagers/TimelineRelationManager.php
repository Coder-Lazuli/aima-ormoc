<?php

namespace App\Filament\Facility\Resources\DonationAttempts\RelationManagers;

use App\Enums\DonationAction;
use App\Filament\Facility\Resources\Concerns\TimelineRelationManager as BaseTimelineRelationManager;
use App\Models\DonationAttemptTimeline;
use App\Services\BloodRequests\RequestLink;
use App\Services\Donations\DonationTargetService;
use App\Support\DonationStageRules;
use Filament\Facades\Filament;
use Filament\Tables\Table;

/**
 * R4.1 — the donation attempt's own domain log, rendered as a chronological
 * feed by devletes/filament-timeline-view. See the base class for why this is
 * a RelationManager and why it is read-only.
 */
class TimelineRelationManager extends BaseTimelineRelationManager
{
    protected static string $relationship = 'timeline';

    protected static ?string $title = 'History';

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->description('Review who recorded each event and when it happened.');
    }

    protected function eventUrl(object $record): ?string
    {
        return match ($record->action) {
            DonationAction::PassedInterview => '#stage-interview',
            DonationAction::PassedPhysicalExamination => '#stage-examination',
            DonationAction::PassedCheckup => '#stage-checkup',
            DonationAction::PassedInitialScreening, DonationAction::ScreeningResultRecorded => '#stage-screening',
            DonationAction::Donated, DonationAction::ScreeningRevealed => '#stage-collection',
            DonationAction::StageCorrected => filled($record->details['stage'] ?? null) ? '#stage-'.$record->details['stage'] : '#attempt-details',
            DonationAction::Deferred, DonationAction::DeferralLifted => '#donor-details',
            DonationAction::ChangeToWalkIn, DonationAction::ChangeToRequested, DonationAction::RequestChanged => parent::eventUrl($record) ?? '#attempt-details',
            DonationAction::Applied, DonationAction::DonorCancelled, DonationAction::BloodBankCancelled => '#attempt-details',
            default => null,
        };
    }

    protected function emptyStateHeading(): string
    {
        return 'No timeline entries';
    }

    protected function emptyStateDescription(): string
    {
        return 'This donation attempt has no recorded events yet.';
    }

    protected function cardTitle(object $record): string
    {
        return $record->titleLabel();
    }

    /**
     * `description` already holds the action label, so that is the card title;
     * what is worth reading underneath is the staff-authored reasoning — the
     * lift reason for a deferral, and the `details` payload for a target
     * change (R4.1 requires those actions to carry one).
     */
    protected function cardContent(object $record): ?string
    {
        // When it happened is the card's own time; when it was written down can be later, since staff
        // may record a step after the fact.
        $lines = $record->created_at !== null ? ['Recorded '.$record->created_at->format('M j, Y g:i A')] : [];

        if ($record->deferral_lift_reason) {
            $lines[] = $record->deferral_lift_reason;
        }

        foreach ($this->detailLines($record) as $line) {
            $lines[] = $line;
        }

        if ($record->isVoided()) {
            $lines[] = 'Superseded — voided when the deferral was lifted (R4.2.4).';
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    protected function detailLines(DonationAttemptTimeline $record): array
    {
        if (! is_array($record->details)) {
            return [];
        }

        return collect($record->details)
            ->map(fn (mixed $value, string $key): string => match (true) {
                // A request the donation is for is a link (cardLinks), not a line of text.
                $this->requestOf($key, $value) !== null => '',
                in_array($key, ['target', 'from', 'to'], true) && is_array($value) => $this->humanize($key).': '.app(DonationTargetService::class)->targetLabel($value, Filament::getTenant()?->getKey()),
                // R4.1: the stage a correction or a late deferral concerns, in words.
                in_array($key, ['stage', 'corrects'], true) && is_string($value) && $value !== '' => $this->humanize($key).': '.DonationStageRules::stageLabel($value),
                // R4.1: what a correction changed, one line each: the old value, then the new.
                $key === 'changes' && is_array($value) => collect($value)
                    ->map(fn (mixed $change, string $field): string => DonationStageRules::fieldLabel($field).': '.(isset($change['changed'])
                        ? 'changed'
                        : $this->stringify($change['from'] ?? '—').' → '.$this->stringify($change['to'] ?? '—')))
                    ->implode("\n"),
                is_scalar($value) && $value !== '' => $this->humanize($key).': '.$this->stringify($value),
                default => '',
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * B62: the request a target, an old target or a new one points at, each a link: a paper request is on no list, so
     * this is the way back to it. A request that cannot be found stays a line of text.
     */
    protected function cardLinks(object $record): array
    {
        if (! is_array($record->details)) {
            return [];
        }

        $viewer = Filament::auth()->user()?->bsfStaffAccount;

        return collect($record->details)
            ->map(function (mixed $value, string $key) use ($viewer): ?array {
                $requestId = $this->requestOf($key, $value);

                if ($requestId === null) {
                    return null;
                }

                $link = app(RequestLink::class)->for($requestId, $viewer, withPatient: true);

                return [
                    'label' => $this->humanize($key).': '.($link['label'] ?? app(DonationTargetService::class)->targetLabel($value, Filament::getTenant()?->getKey())),
                    'url' => $link['url'] ?? null,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /** The request id when a details entry is a target on a request, else null. */
    private function requestOf(string $key, mixed $value): ?string
    {
        return in_array($key, ['target', 'from', 'to'], true) && is_array($value) && ($value['type'] ?? null) === 'REQUESTED' && filled($value['request_id'] ?? null)
            ? (string) $value['request_id']
            : null;
    }

    protected function humanize(string $key): string
    {
        return ucfirst(str_replace(['_', '-'], ' ', $key));
    }

    protected function stringify(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'Yes' : 'No') : (string) $value;
    }
}
