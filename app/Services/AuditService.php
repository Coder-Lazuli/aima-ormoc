<?php

namespace App\Services;

use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\User;
use RuntimeException;

class AuditService
{
    /**
     * Record a single audit event against an audit_action_types code.
     *
     * @param  array<string, mixed>  $details
     */
    public function record(
        string $code,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?string $description = null,
        array $details = [],
        ?User $actor = null,
        ?string $actorRole = null,
        bool $isSystem = false,
    ): Audit {
        $actionType = AuditActionType::query()
            ->where('code', $code)
            ->first();

        if ($actionType === null) {
            throw new RuntimeException("Unknown audit action code [{$code}].");
        }

        $actor ??= auth()->user();

        return Audit::create([
            'actor_id' => $isSystem ? null : $actor?->id,
            'actor_role' => $isSystem ? null : ($actorRole ?? $this->resolveActorRole($actor)),
            'is_system' => $isSystem,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'action_id' => $actionType->id,
            'description' => $description,
            'details' => $details,
        ]);
    }

    private function resolveActorRole(?User $actor): ?string
    {
        if ($actor === null) {
            return null;
        }

        if ($actor->appAdminAccount()->exists()) {
            return 'APP_ADMINISTRATOR';
        }

        return 'ALL';
    }
}
