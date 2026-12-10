<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;

class AuditLogger
{
    /**
     * @param  array<string, mixed>|null  $beforeState
     * @param  array<string, mixed>|null  $afterState
     */
    public function record(
        ?User $actor,
        string $action,
        ?string $targetType,
        ?string $targetLabel,
        ?array $beforeState = null,
        ?array $afterState = null,
        string $result = 'success',
        ?string $notes = null,
        ?string $ipAddress = null,
    ): AuditLog {
        return AuditLog::create([
            'user_id' => $actor?->id,
            'actor_name' => $actor ? $actor->name : 'Sistem NetWatch',
            'actor_role' => $actor ? $actor->role : 'system',
            'action' => $action,
            'target_type' => $targetType,
            'target_label' => $targetLabel,
            'before_state' => $beforeState,
            'after_state' => $afterState,
            'result' => $result,
            'notes' => $notes,
            'ip_address' => $ipAddress ?? request()?->ip(),
            'created_at' => now(),
        ]);
    }
}
