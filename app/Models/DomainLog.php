<?php

namespace App\Models;

use App\Enums\BloodBatchAction;
use App\Enums\BloodDriveAction;
use App\Enums\BloodUnitAction;
use App\Enums\DonationAction;
use App\Enums\RequestUnitAction;
use App\Services\DomainLogs\DomainLogQuery;
use App\Support\DomainLogSource;
use App\Support\Label;
use App\Support\ShortCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * R7.5 — one row of the unified domain log.
 *
 * Not a table. This is a projection over the `domain_logs` union built by
 * {@see DomainLogQuery}, so the model is strictly
 * read-only: there is no `id` to mutate, no `created_at`/`updated_at` to
 * maintain, and nothing here is ever written. Every write goes to the
 * underlying per-source timeline through its own action.
 *
 * `log_uid` is synthetic — a source-prefixed id — because each source counts
 * ids from 1 independently and a Filament table still needs one stable key per
 * row for selection and pagination.
 *
 * @property string $log_uid
 * @property string $source
 * @property string|null $subject_ref
 * @property string $action
 * @property string $description
 * @property Carbon $occured_at
 * @property string|null $recorded_by
 * @property Carbon|null $voided_at
 * @property string|null $voided_by
 * @property Carbon|null $deferral_timeline_voided_at
 * @property string|null $deferral_timeline_voided_by
 */
class DomainLog extends Model
{
    protected $table = 'domain_logs';

    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    protected $primaryKey = 'log_uid';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * Read-only by construction: nothing in this system updates a domain log.
     */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'occured_at' => 'datetime',
            'voided_at' => 'datetime',
            'deferral_timeline_voided_at' => 'datetime',
        ];
    }

    public function getSourceEnum(): ?DomainLogSource
    {
        return DomainLogSource::tryFrom((string) $this->source);
    }

    /** The action as the source's own enum names it, or the code made readable. */
    public function actionLabel(): string
    {
        $enum = match ($this->getSourceEnum()) {
            DomainLogSource::BloodUnit => BloodUnitAction::class,
            DomainLogSource::DonationAttempt => DonationAction::class,
            DomainLogSource::RequestUnit => RequestUnitAction::class,
            DomainLogSource::BloodDrive => BloodDriveAction::class,
            DomainLogSource::BloodBatch => BloodBatchAction::class,
            default => null,
        };

        return ($enum === null ? null : $enum::tryFrom((string) $this->action)?->getLabel()) ?? Label::of((string) $this->action);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'recorded_by');
    }

    /** B62: the request the entry is for, when it is for one (a unit's, a slot's or the request's own). */
    public function request(): BelongsTo
    {
        return $this->belongsTo(BloodRequest::class, 'request_ref');
    }

    /**
     * R7.5: "corrected" is computed per source, never unified in the query.
     * The two mechanisms are deliberately different facts and a single
     * boolean over them would be a lie:
     *
     * - R4.2.8's `voided_at` marks a general backdated correction on a blood
     *   unit event — the entry is wrong and a later accurate one supersedes it.
     * - R4.2.4's `deferral_timeline_voided_at` marks a `DEFERRED` entry retired
     *   because an administrator lifted the deferral. The deferral was real; it
     *   simply no longer stands.
     *
     * @return string|null 'corrected', 'deferral lifted', or null.
     */
    public function correctionLabel(): ?string
    {
        if ($this->voided_at !== null) {
            return 'corrected';
        }

        if ($this->deferral_timeline_voided_at !== null) {
            return 'deferral lifted';
        }

        return null;
    }

    /**
     * The source's own subject reference, labeled for display. Kept as a plain
     * string so the list can render all four sources without resolving a
     * relation per row across four different parent tables.
     */
    public function subjectLabel(): string
    {
        $ref = $this->subject_ref;

        if ($ref === null || $ref === '') {
            return '—';
        }

        return match ($this->getSourceEnum()) {
            DomainLogSource::BloodUnit => "Unit #{$ref}",
            DomainLogSource::DonationAttempt => "Attempt #{$ref}",
            // A slot's id is a number; a request's is a uuid (B68).
            DomainLogSource::RequestUnit => ctype_digit((string) $ref) ? "Slot #{$ref}" : 'Request #'.ShortCode::of((string) $ref),
            DomainLogSource::BloodDrive => "Drive #{$ref}",
            DomainLogSource::BloodBatch => 'Batch #'.ShortCode::of((string) $ref),
            default => "#{$ref}",
        };
    }

    public function scopeOfSource(Builder $query, DomainLogSource $source): Builder
    {
        return $query->where('source', $source->value);
    }
}
