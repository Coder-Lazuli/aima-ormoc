<?php

namespace App\Services\DomainLogs;

use App\Enums\RequestUnitAction;
use App\Models\DomainLog;
use App\Models\DonationAttempt;
use App\Models\FacilityPersonnel;
use App\Support\DomainLogSource;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * R7.5 — the `domain_logs` union.
 *
 * One chronological feed across the domain logs, normalized to common columns
 * so a single table can render all of them, with each source's correction
 * fields passed through unmodified and NULL where a source has none.
 *
 * Two properties are load-bearing and easy to lose:
 *
 * 1. **Ordered by `occured_at`, never `created_at`.** A backdated entry (a
 *    late `RETURNED_UNOPENED`, a corrected discard) must sort into the position
 *    it actually happened, not the moment staff typed it. This is the entire
 *    reason the source tables carry a split `occured_at`/`created_at`.
 *
 * 2. **Each source keeps its own correction semantics.** `blood_unit_timeline`
 *    has R4.2.8's general `voided_at`/`voided_by`; `donation_attempt_timeline`
 *    has only R4.2.4's narrower deferral-lift pair. Those are different
 *    mechanisms, so the union carries both shapes and does not collapse them
 *    into one "corrected" flag — the indicator is computed per source in the
 *    table, never baked into the query.
 */
class DomainLogQuery
{
    /**
     * The only three `blood_drive_timeline` actions a partner facility may see:
     * the accept/decline/withdraw that are the partner's own admin action on the
     * host's drive. Every other action is the host's management of its drive.
     */
    private const PARTNER_OWN_ACTIONS = [
        'INVITED_BSF_ACCEPTED',
        'INVITED_BSF_DECLINED',
        'INVITED_BSF_WITHDRAWN',
    ];

    /**
     * The union restricted to one facility, per v13's per-source scoping rule.
     *
     * The facility filter is applied *inside* each SELECT rather than around
     * the union. The four sources share no facility column, so a single outer
     * `WHERE` could not be written correctly — blood-unit rows carry it inline
     * (`bsf_verified_id_at_time`), two must join out to their owning
     * attempt/request first, and the drive source needs a two-part clause that
     * an outer `WHERE` has no way to express.
     */
    /**
     * @param  int|null  $latest  keep only the newest this many rows of each source. The newest N of the whole feed are
     *                            among the newest N of its sources, so a caller that wants only the latest few (the
     *                            dashboard) gets the same rows without the database building and sorting the whole
     *                            history of every source first. Null keeps everything.
     */
    public static function unionFor(int|string|null $bsfVerifiedId, ?int $latest = null): Builder
    {
        $selects = array_map(
            static fn (DomainLogSource $source): Builder => self::newest(self::selectFor($source, $bsfVerifiedId), $source, $latest),
            DomainLogSource::cases(),
        );

        // Reduce over the TAIL only. Seeding the reduce with $selects[0] and
        // then reducing the full array would invoke the callback as
        // ($selects[0], $selects[0]) first, unioning a query with itself and
        // recursing forever when the grammar compiles it.
        return array_reduce(
            array_slice($selects, 1),
            static fn (Builder $carry, Builder $next): Builder => $carry->unionAll($next),
            $selects[0],
        );
    }

    /**
     * R3.8, R7.5: the feed narrowed to what a listed person did, over the union as it is built (so no source's own select
     * changes). The logs never hold a name, so a person is found through the records that name them, by id:
     *
     *  - a step of a donation attempt: the attempt's entry that records that step (PERSONNEL_STEP_ACTIONS), for an attempt
     *    that names the person in that step's field;
     *  - a blood request they are the physician of: the request's "Request made" entries.
     *
     * Another person's steps on the same attempt are not theirs, so they are left out. The log follows who is named now: a
     * rename or a merge carries the rows over, and a person a correction replaced no longer matches the step they did.
     *
     * @param  EloquentBuilder<DomainLog>  $query
     * @return EloquentBuilder<DomainLog>
     */
    public static function forPerson(EloquentBuilder $query, FacilityPersonnel $person): EloquentBuilder
    {
        return $query->where(function (EloquentBuilder $query) use ($person): void {
            foreach (DonationAttempt::PERSONNEL_STEP_ACTIONS as $column => $action) {
                $query->orWhere(fn (EloquentBuilder $step): EloquentBuilder => $step
                    ->where('source', DomainLogSource::DonationAttempt->value)
                    ->where('action', $action)
                    ->whereIn('subject_ref', DB::table('donation_attempts')
                        ->select('id')
                        ->where('blood_bank_id', $person->bsf_verified_id)
                        ->where("{$column}_personnel_id", $person->getKey())));
            }

            $query->orWhere(fn (EloquentBuilder $request): EloquentBuilder => $request
                ->where('source', DomainLogSource::RequestUnit->value)
                ->where('action', RequestUnitAction::RequestMade->value)
                ->whereIn('request_ref', DB::table('blood_requests')
                    ->select('id')
                    ->where('from_verified_bsf_id', $person->bsf_verified_id)
                    ->where('physician_personnel_id', $person->getKey())));
        });
    }

    /**
     * One source's rows cut to the newest $latest, in the order the feed sorts them (when it happened, then the row's id).
     */
    private static function newest(Builder $query, DomainLogSource $source, ?int $latest): Builder
    {
        if ($latest === null) {
            return $query;
        }

        [$when, $id] = match ($source) {
            DomainLogSource::BloodUnit => ['blood_unit_timeline.occured_at', 'blood_unit_timeline.id'],
            DomainLogSource::DonationAttempt => ['donation_attempt_timeline.occured_at', 'donation_attempt_timeline.id'],
            DomainLogSource::RequestUnit => ['request_unit_timeline.occured_at', 'request_unit_timeline.id'],
            // Dated by created_at here, as the union dates it.
            DomainLogSource::BloodDrive => ['blood_drive_timeline.created_at', 'blood_drive_timeline.id'],
            DomainLogSource::BloodBatch => ['blood_batch_timeline.occured_at', 'blood_batch_timeline.id'],
        };

        return $query->orderByDesc($when)->orderByDesc($id)->limit($latest);
    }

    private static function selectFor(DomainLogSource $source, int|string|null $bsfVerifiedId): Builder
    {
        return match ($source) {
            DomainLogSource::BloodUnit => self::bloodUnitSelect($bsfVerifiedId),
            DomainLogSource::DonationAttempt => self::donationAttemptSelect($bsfVerifiedId),
            DomainLogSource::RequestUnit => self::requestUnitSelect($bsfVerifiedId),
            DomainLogSource::BloodDrive => self::bloodDriveSelect($bsfVerifiedId),
            DomainLogSource::BloodBatch => self::bloodBatchSelect($bsfVerifiedId),
        };
    }

    private static function bloodUnitSelect(int|string|null $bsfVerifiedId): Builder
    {
        $query = DB::table('blood_unit_timeline')
            ->select([
                DB::raw("'".DomainLogSource::BloodUnit->value."' AS source"),
                DB::raw(self::uidExpression(DomainLogSource::BloodUnit, 'blood_unit_timeline.id')),
                'blood_unit_timeline.blood_id AS subject_ref',
                // B62: the request the entry is for, so the feed can name and open it.
                'blood_unit_timeline.request_id AS request_ref',
                'blood_unit_timeline.action',
                'blood_unit_timeline.description',
                'blood_unit_timeline.occured_at',
                'blood_unit_timeline.recorded_by',
                // R4.2.8's general correction pair — the only one this source has.
                'blood_unit_timeline.voided_at',
                'blood_unit_timeline.voided_by',
                DB::raw('NULL AS deferral_timeline_voided_at'),
                DB::raw('NULL AS deferral_timeline_voided_by'),
            ]);

        // R7.5: scoped via bsf_verified_id_at_time, i.e. only the periods this
        // facility actually held custody. No join needed — the column is
        // denormalized onto the row precisely so this requires no traversal.
        return self::scopedTo($query, 'blood_unit_timeline.bsf_verified_id_at_time', $bsfVerifiedId);
    }

    private static function donationAttemptSelect(int|string|null $bsfVerifiedId): Builder
    {
        $query = DB::table('donation_attempt_timeline')
            ->join(
                'donation_attempts',
                'donation_attempts.id',
                '=',
                'donation_attempt_timeline.donation_attempt_id'
            )
            ->select([
                DB::raw("'".DomainLogSource::DonationAttempt->value."' AS source"),
                DB::raw(self::uidExpression(DomainLogSource::DonationAttempt, 'donation_attempt_timeline.id')),
                DB::raw('donation_attempt_timeline.donation_attempt_id AS subject_ref'),
                DB::raw('NULL AS request_ref'),
                'donation_attempt_timeline.action',
                'donation_attempt_timeline.description',
                'donation_attempt_timeline.occured_at',
                'donation_attempt_timeline.recorded_by',
                DB::raw('NULL AS voided_at'),
                DB::raw('NULL AS voided_by'),
                // R4.2.4's deferral-lift void only. Not a general correction
                // mechanism: Appendix A defers one for this table.
                'donation_attempt_timeline.deferral_timeline_voided_at',
                'donation_attempt_timeline.deferral_timeline_voided_by',
            ]);

        // R7.5: the collecting/holding facility, reached through the attempt.
        return self::scopedTo($query, 'donation_attempts.blood_bank_id', $bsfVerifiedId);
    }

    private static function requestUnitSelect(int|string|null $bsfVerifiedId): Builder
    {
        $query = DB::table('request_unit_timeline')
            ->join(
                'blood_requests',
                'blood_requests.id',
                '=',
                'request_unit_timeline.blood_request_id'
            )
            ->select([
                DB::raw("'".DomainLogSource::RequestUnit->value."' AS source"),
                DB::raw(self::uidExpression(DomainLogSource::RequestUnit, 'request_unit_timeline.id')),
                // B68: the slot, or the request itself for an event of the request.
                DB::raw('COALESCE(request_unit_timeline.request_unit_id, request_unit_timeline.blood_request_id) AS subject_ref'),
                'request_unit_timeline.blood_request_id AS request_ref',
                'request_unit_timeline.action',
                'request_unit_timeline.description',
                'request_unit_timeline.occured_at',
                'request_unit_timeline.recorded_by',
                DB::raw('NULL AS voided_at'),
                DB::raw('NULL AS voided_by'),
                DB::raw('NULL AS deferral_timeline_voided_at'),
                DB::raw('NULL AS deferral_timeline_voided_by'),
            ]);

        // R7.5 (and R7.4): the *requesting* facility only, never the handling
        // facility. The handling facility sees its own commitment through its
        // own inventory, not through the requesting facility's request log.
        return self::scopedTo($query, 'blood_requests.from_verified_bsf_id', $bsfVerifiedId);
    }

    /**
     * R4.2.10's `blood_batch_timeline`: the events of a batch itself (created, units added or removed, handed to the
     * courier, returned, closed, cancelled). The *sending* facility's only, like a request's log is the requesting
     * facility's: the receiving facility reads a batch through its own Inbound page (R7.4), never through the sender's log.
     * What happened to each unit in it is the unit's own entry, in the blood unit source. Nothing is backdated or voided, so
     * the four correction fields are NULL.
     */
    private static function bloodBatchSelect(int|string|null $bsfVerifiedId): Builder
    {
        $query = DB::table('blood_batch_timeline')
            ->join(
                'blood_batches',
                'blood_batches.id',
                '=',
                'blood_batch_timeline.blood_batch_id'
            )
            ->select([
                DB::raw("'".DomainLogSource::BloodBatch->value."' AS source"),
                DB::raw(self::uidExpression(DomainLogSource::BloodBatch, 'blood_batch_timeline.id')),
                DB::raw('blood_batch_timeline.blood_batch_id AS subject_ref'),
                // A batch for a request names it, so the feed can name and open the request too.
                DB::raw('blood_batches.request_id AS request_ref'),
                'blood_batch_timeline.action',
                'blood_batch_timeline.description',
                'blood_batch_timeline.occured_at',
                'blood_batch_timeline.recorded_by',
                DB::raw('NULL AS voided_at'),
                DB::raw('NULL AS voided_by'),
                DB::raw('NULL AS deferral_timeline_voided_at'),
                DB::raw('NULL AS deferral_timeline_voided_by'),
            ]);

        return self::scopedTo($query, 'blood_batches.from_verified_bsf_id', $bsfVerifiedId);
    }

    /**
     * R5.3's `blood_drive_timeline`, the one source that does not reuse an
     * existing scoping rule and the one source whose own visibility rule v13
     * spells out in full:
     *
     * - the host facility (`blood_drives.headed_by_verified_bsf`) sees every
     *   row for their own drives;
     * - a partner facility sees only the rows recording *their own* decision —
     *   `action IN (…) AND partner_bsf_id = :viewer` — nothing else about how
     *   the host manages the drive.
     *
     * `occured_at` is aliased from `created_at` rather than stored: this table
     * never backdates, so a real column would be a permanent duplicate of a
     * field that can never diverge. All four correction fields are `NULL` —
     * there is no void or backdate concept here at all.
     */
    private static function bloodDriveSelect(int|string|null $bsfVerifiedId): Builder
    {
        $query = DB::table('blood_drive_timeline')
            ->join(
                'blood_drives',
                'blood_drives.id',
                '=',
                'blood_drive_timeline.blood_drive_id'
            )
            ->select([
                DB::raw("'".DomainLogSource::BloodDrive->value."' AS source"),
                DB::raw(self::uidExpression(DomainLogSource::BloodDrive, 'blood_drive_timeline.id')),
                DB::raw('blood_drive_timeline.blood_drive_id AS subject_ref'),
                DB::raw('NULL AS request_ref'),
                'blood_drive_timeline.action',
                'blood_drive_timeline.description',
                DB::raw('blood_drive_timeline.created_at AS occured_at'),
                'blood_drive_timeline.recorded_by',
                DB::raw('NULL AS voided_at'),
                DB::raw('NULL AS voided_by'),
                DB::raw('NULL AS deferral_timeline_voided_at'),
                DB::raw('NULL AS deferral_timeline_voided_by'),
            ]);

        return $query->where(function (Builder $query) use ($bsfVerifiedId): void {
            $query
                ->whereIn('blood_drives.headed_by_verified_bsf', self::scopeIds($bsfVerifiedId))
                ->orWhere(function (Builder $query) use ($bsfVerifiedId): void {
                    $query
                        ->whereIn('blood_drive_timeline.action', self::PARTNER_OWN_ACTIONS)
                        ->whereIn('blood_drive_timeline.partner_bsf_id', self::scopeIds($bsfVerifiedId));
                });
        });
    }

    /**
     * Scopes one source's SELECT to the viewing facility.
     *
     * A null facility (no tenant resolved) yields an empty `whereIn`, which
     * compiles to `0 = 1` — an empty result rather than an unfiltered one. A
     * sentinel id would work by accident (no row ever has it) but hides the
     * intent, and would silently become a match if ids were ever non-positive.
     */
    private static function scopedTo(Builder $query, string $column, int|string|null $bsfVerifiedId): Builder
    {
        return $query->whereIn($column, self::scopeIds($bsfVerifiedId));
    }

    /**
     * @return array<int|string>
     */
    private static function scopeIds(int|string|null $bsfVerifiedId): array
    {
        return $bsfVerifiedId === null ? [] : [$bsfVerifiedId];
    }

    /**
     * MySQL and SQLite disagree on string concatenation (CONCAT vs ||), and the
     * test suite runs on SQLite while production runs on MySQL. Resolving the
     * operator once here keeps both drivers on the same shape.
     */
    private static function uidExpression(DomainLogSource $source, string $column): string
    {
        $literal = $source->uidPrefix();

        if (DB::connection()->getDriverName() === 'mysql') {
            return "CONCAT('{$literal}', {$column}) AS log_uid";
        }

        return "('{$literal}' || {$column}) AS log_uid";
    }
}
