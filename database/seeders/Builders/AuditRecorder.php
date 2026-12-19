<?php

declare(strict_types=1);

namespace Database\Seeders\Builders;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Idempotent backdated writer for seeded activity log rows.
 *
 * Creates rows only through AuditLogger::record() and then backdates them
 * with forceFill()->saveQuietly(); ActivityLog rows are never updated or
 * deleted, so the append-only guard stays intact.
 */
final class AuditRecorder
{
    public function recordIfMissing(
        AuditLogger $audit,
        ?User $actor,
        string $action,
        string $description,
        ?Model $subject,
        Carbon $timestamp,
        ?string $branchId
    ): void {
        $modelType = $subject !== null ? $subject::class : null;
        $modelId = $subject?->getKey();
        $effectiveBranchId = $branchId ?? $actor?->branch_id;

        $query = ActivityLog::query()
            ->where('action', $action)
            ->where('description', Str::limit($description, 255, ''));

        if ($modelType === null) {
            $query->whereNull('model_type');
        } else {
            $query->where('model_type', $modelType);
        }

        if ($modelId === null) {
            $query->whereNull('model_id');
        } else {
            $query->where('model_id', (string) $modelId);
        }

        if ($effectiveBranchId === null) {
            $query->whereNull('branch_id');
        } else {
            $query->where('branch_id', $effectiveBranchId);
        }

        if ($query->exists()) {
            return;
        }

        $audit->record($actor, $action, $description, $subject, [], $branchId)
            ->forceFill([
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ])
            ->saveQuietly();
    }
}
