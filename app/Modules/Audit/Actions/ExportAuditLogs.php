<?php

declare(strict_types=1);

namespace App\Modules\Audit\Actions;

use App\Models\Branch;
use App\Models\User;
use App\Modules\Audit\Queries\AuditLogList;
use App\Modules\Audit\Support\AuditLogExporter;
use App\Services\AuditLogger;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExportAuditLogs
{
    private const MAX_ROWS = 50000;

    public function __construct(
        private readonly AuditLogList $logs,
        private readonly AuditLogExporter $exporter,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function execute(User $actor, array $filters): StreamedResponse
    {
        $format = $filters['format'] ?? null;

        if (! is_string($format) || ! in_array($format, ['xlsx', 'csv'], true)) {
            abort(422);
        }

        $scope = $this->resolveScope($actor, $filters);
        $auditBranchId = $scope['audit_branch_id'];

        $exportLog = $this->audit->record(
            $actor,
            AuditLogger::EXPORT,
            sprintf('Mengekspor jejak audit (%s).', strtoupper($format)),
            null,
            [
                'format' => $format,
                'branch_id' => $auditBranchId,
            ],
            $auditBranchId,
        );

        $query = $this->logs->query($filters, $actor)
            ->without('user')
            ->with('branch')
            ->select([
                'activity_logs.id',
                'activity_logs.branch_id',
                'activity_logs.username',
                'activity_logs.role',
                'activity_logs.action',
                'activity_logs.model_type',
                'activity_logs.model_id',
                'activity_logs.description',
                'activity_logs.ip_address',
                'activity_logs.created_at',
            ])
            ->where('activity_logs.id', '!=', $exportLog->id)
            ->orderByDesc('activity_logs.created_at')
            ->orderByDesc('activity_logs.id')
            ->limit(self::MAX_ROWS);

        $filename = sprintf(
            'jejak-audit-%s-%s.%s',
            $scope['scope'],
            now()->format('Y-m-d'),
            $format,
        );

        return $this->exporter->stream($query, $format, $filename);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{scope: string, audit_branch_id: string|null}
     */
    private function resolveScope(User $actor, array $filters): array
    {
        if ($actor->role !== 'owner') {
            if ($actor->branch_id === null) {
                abort(403);
            }

            $auditBranchId = (string) $actor->branch_id;
            $branch = Branch::query()->find($auditBranchId);
        } else {
            $requested = $filters['branch_id'] ?? null;

            if (is_string($requested) && $requested !== '' && $requested !== 'all' && Str::isUuid($requested)) {
                $branch = Branch::query()->find($requested);

                if ($branch === null) {
                    abort(422);
                }

                $auditBranchId = $branch->id;
            } else {
                $branch = null;
                $auditBranchId = null;
            }
        }

        if ($branch === null) {
            $scope = $auditBranchId === null ? 'all' : 'cabang';
        } else {
            $rawSlug = is_string($branch->code) && $branch->code !== ''
                ? $branch->code
                : $branch->name;

            $scope = Str::slug($rawSlug) ?: 'cabang';
        }

        return [
            'scope' => $scope,
            'audit_branch_id' => $auditBranchId,
        ];
    }
}
