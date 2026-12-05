<?php

namespace Database\Seeders\Concerns;

use App\Models\User;
use App\Services\AuditService;

trait RecordsAimaAudits
{
    /**
     * Record an audit event attributed to an app administrator actor.
     *
     * @param  array<string, mixed>  $details
     */
    protected function recordAudit(
        User $actor,
        string $code,
        string $subjectType,
        int $subjectId,
        string $description,
        array $details = [],
    ): void {
        app(AuditService::class)->record(
            code: $code,
            subjectType: $subjectType,
            subjectId: $subjectId,
            description: $description,
            details: $details,
            actor: $actor,
            actorRole: 'APP_ADMINISTRATOR',
        );
    }
}
