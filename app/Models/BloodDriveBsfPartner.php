<?php

namespace App\Models;

use Database\Factories\BloodDriveBsfPartnerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * R5.3 - a verified BSF's invitation to, or acceptance of, a partnership on a
 * drive.
 *
 * The row is deleted on decline and on withdrawal, so its existence means
 * "invited or accepted" and never "declined". R5.3-AC7 makes that deletion the
 * mechanism and leaves `blood_drive_timeline` to hold the history, which is why
 * there is no status column: a stored status would make this row authoritative
 * for something the requirements hand to the timeline instead.
 *
 * @property int $id
 * @property int $blood_drive_id
 * @property int $partner_bsf_id
 * @property Carbon $invited_at
 * @property Carbon|null $accepted_at
 */
class BloodDriveBsfPartner extends Model
{
    /** @use HasFactory<BloodDriveBsfPartnerFactory> */
    use HasFactory;

    protected $table = 'blood_drive_bsf_partners';

    /**
     * The migration has no created_at/updated_at - the row's own age is
     * `invited_at`. Eloquent's default would try to write two columns that do
     * not exist, so this is off rather than merely unfilled.
     */
    public $timestamps = false;

    protected $fillable = [
        'blood_drive_id',
        'partner_bsf_id',
        'invited_at',
        'accepted_at',
    ];

    protected function casts(): array
    {
        return [
            'invited_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    public function drive(): BelongsTo
    {
        return $this->belongsTo(BloodDrive::class, 'blood_drive_id');
    }

    public function partnerBsf(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'partner_bsf_id');
    }

    /**
     * Schema-resolved: the requirement says "an accepted
     * `blood_drive_bsf_partners` row" without defining accepted, and with the
     * row deleted on decline/withdraw there is nothing else to read. This
     * nullable pair is the only pending-vs-accepted discriminator, so a pending
     * invitation is deliberately not a participation basis for linking (TAC4).
     */
    public function isAccepted(): bool
    {
        return $this->accepted_at !== null;
    }
}
