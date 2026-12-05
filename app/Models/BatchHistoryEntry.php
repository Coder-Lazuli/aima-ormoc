<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * R4.2.10, R7.5: one line of a batch's history, as BatchHistory::query reads it: an event of the batch itself (`kind` 0) or an
 * entry of one of its units that names the batch (`kind` 1, with the unit in `blood_id`). It is not a table: the two timelines are
 * read together as a sub-query, so a history table can group, order and page them as one list. Read-only.
 *
 * @property string $uid
 * @property int $kind
 * @property int $source_id
 * @property string $action
 * @property string|null $description
 * @property string|null $notes
 * @property string|null $recorded_by
 * @property string|null $blood_id
 */
class BatchHistoryEntry extends Model
{
    /** The name the sub-query is read under (BatchHistory::query), so a column asked for by the model's table is found. */
    protected $table = 'batch_history';

    protected $primaryKey = 'uid';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['occured_at' => 'datetime', 'kind' => 'integer'];
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'recorded_by');
    }
}
