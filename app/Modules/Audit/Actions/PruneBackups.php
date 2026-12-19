<?php

declare(strict_types=1);

namespace App\Modules\Audit\Actions;

use App\Models\BackupSetting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRetention;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PruneBackups
{
    public function __construct(
        private readonly BackupRetention $retention,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{pruned: array{local: int, remote: int}, errors: array<string, string>}
     */
    public function execute(User $actor, BackupSetting $settings): array
    {
        /** @var array{local: int, remote: int} $pruned */
        $pruned = ['local' => 0, 'remote' => 0];

        /** @var array<string, string> $errors */
        $errors = [];

        try {
            $pruned['local'] = $this->retention->prune(
                (string) config('backup.disks.local'),
                $this->windows($settings, 'local'),
            );
        } catch (Throwable $e) {
            $this->logFailure($actor, 'local', $e);
            $errors['local'] = $e->getMessage();
        }

        if ($settings->remoteConfigured()) {
            try {
                $pruned['remote'] = $this->retention->prune(
                    (string) config('backup.disks.remote'),
                    $this->windows($settings, 'remote'),
                );
            } catch (Throwable $e) {
                $this->logFailure($actor, 'remote', $e);
                $errors['remote'] = $e->getMessage();
            }
        }

        $this->audit->record(
            $actor,
            AuditLogger::PRUNE,
            'Menerapkan retensi backup sekarang.',
            null,
            [
                'pruned' => $pruned,
                'errors' => $errors,
            ],
            $actor->branch_id,
        );

        return [
            'pruned' => $pruned,
            'errors' => $errors,
        ];
    }

    /**
     * @return array{daily: int, weekly: int, monthly: int, yearly: int}
     */
    private function windows(BackupSetting $settings, string $destination): array
    {
        return [
            'daily' => (int) $settings->getAttribute($destination.'_daily_days'),
            'weekly' => (int) $settings->getAttribute($destination.'_weekly_weeks'),
            'monthly' => (int) $settings->getAttribute($destination.'_monthly_months'),
            'yearly' => (int) $settings->getAttribute($destination.'_yearly_years'),
        ];
    }

    private function logFailure(User $actor, string $destination, Throwable $e): void
    {
        Log::error('Backup retention failed.', [
            'user_id' => $actor->id,
            'branch_id' => $actor->branch_id,
            'destination' => $destination,
            'error' => $e->getMessage(),
        ]);
    }
}
