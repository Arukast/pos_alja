<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Branch;
use App\Models\Invoice;
use App\Models\User;
use App\Support\BranchReceiptSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BranchService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Create a new branch and log activity.
     */
    public function createBranch(array $data, User $actor): Branch
    {
        return DB::transaction(function () use ($data, $actor): Branch {
            $incomingSettings = is_array($data['settings'] ?? null) ? $data['settings'] : [];
            $resellerDiscount = (float) ($data['reseller_discount_percent'] ?? ($incomingSettings['reseller_discount_percent'] ?? 0));
            $settings = BranchReceiptSettings::merge(
                ['reseller_discount_percent' => $resellerDiscount],
                $data,
            );

            $branch = Branch::create([
                'name' => $data['name'],
                'code' => $data['code'] ?? null,
                'address' => $data['address'] ?? null,
                'phone' => $data['phone'] ?? null,
                'is_active' => $data['is_active'] ?? true,
                'reseller_discount_percent' => $resellerDiscount,
                'min_dp_percent' => round((float) ($data['min_dp_percent'] ?? 70.0), 2),
                'priority_high_fee_type' => $data['priority_high_fee_type'] ?? 'percent',
                'priority_high_fee_value' => round((float) ($data['priority_high_fee_value'] ?? 0), 2),
                'priority_urgent_fee_type' => $data['priority_urgent_fee_type'] ?? 'percent',
                'priority_urgent_fee_value' => round((float) ($data['priority_urgent_fee_value'] ?? 0), 2),
                'settings' => $settings,
            ]);

            $this->audit->record(
                $actor,
                'CREATE',
                "Membuat cabang: {$branch->name} ({$branch->code})",
                $branch,
                $branch->toArray(),
                branchId: $branch->id,
            );

            return $branch;
        });
    }

    /**
     * Update an existing branch and log activity.
     */
    public function updateBranch(Branch $branch, array $data, User $actor): Branch
    {
        return DB::transaction(function () use ($branch, $data, $actor): Branch {
            $locked = Branch::query()
                ->whereKey($branch->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (array_key_exists('is_active', $data) && ! (bool) $data['is_active']) {
                $this->ensureNotLastActiveBranch($locked, 'is_active', 'Cabang aktif terakhir tidak dapat dinonaktifkan.');
            }

            $oldData = $locked->toArray();

            $incomingSettings = is_array($data['settings'] ?? null) ? $data['settings'] : [];
            $resellerDiscount = array_key_exists('reseller_discount_percent', $data)
                ? (float) $data['reseller_discount_percent']
                : (array_key_exists('reseller_discount_percent', $incomingSettings) && $incomingSettings['reseller_discount_percent'] !== null
                    ? (float) $incomingSettings['reseller_discount_percent']
                    : (float) $locked->reseller_discount_percent);
            $settings = is_array($locked->settings) ? $locked->settings : [];
            $settings['reseller_discount_percent'] = $resellerDiscount;
            $settings = BranchReceiptSettings::merge($settings, $data);

            $locked->update([
                'name' => $data['name'],
                'code' => $data['code'] ?? null,
                'address' => $data['address'] ?? null,
                'phone' => $data['phone'] ?? null,
                'is_active' => $data['is_active'] ?? $locked->is_active,
                'reseller_discount_percent' => $resellerDiscount,
                'min_dp_percent' => array_key_exists('min_dp_percent', $data)
                    ? round((float) $data['min_dp_percent'], 2)
                    : (float) $locked->min_dp_percent,
                'priority_high_fee_type' => $data['priority_high_fee_type'] ?? $locked->priority_high_fee_type,
                'priority_high_fee_value' => array_key_exists('priority_high_fee_value', $data)
                    ? round((float) $data['priority_high_fee_value'], 2)
                    : (float) $locked->priority_high_fee_value,
                'priority_urgent_fee_type' => $data['priority_urgent_fee_type'] ?? $locked->priority_urgent_fee_type,
                'priority_urgent_fee_value' => array_key_exists('priority_urgent_fee_value', $data)
                    ? round((float) $data['priority_urgent_fee_value'], 2)
                    : (float) $locked->priority_urgent_fee_value,
                'settings' => $settings,
            ]);

            $newData = $locked->fresh()->toArray();

            $this->audit->record(
                $actor,
                'UPDATE',
                "Memperbarui cabang: {$locked->name} ({$locked->code})",
                $locked,
                [
                    'before' => $oldData,
                    'after' => $newData,
                ],
                branchId: $locked->id,
            );

            return $locked;
        });
    }

    /**
     * Update a manager's own branch settings and log activity.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateBranchSettings(Branch $branch, array $data, User $actor): Branch
    {
        return DB::transaction(function () use ($branch, $data, $actor): Branch {
            $locked = Branch::query()
                ->whereKey($branch->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $oldData = $locked->toArray();

            $incomingSettings = is_array($data['settings'] ?? null) ? $data['settings'] : [];
            $resellerDiscount = array_key_exists('reseller_discount_percent', $data)
                ? (float) $data['reseller_discount_percent']
                : (array_key_exists('reseller_discount_percent', $incomingSettings) && $incomingSettings['reseller_discount_percent'] !== null
                    ? (float) $incomingSettings['reseller_discount_percent']
                    : (float) $locked->reseller_discount_percent);
            $settings = is_array($locked->settings) ? $locked->settings : [];
            $settings['reseller_discount_percent'] = $resellerDiscount;
            $settings = BranchReceiptSettings::merge($settings, $data);

            $locked->update([
                'phone' => array_key_exists('phone', $data) ? $data['phone'] : $locked->phone,
                'address' => array_key_exists('address', $data) ? $data['address'] : $locked->address,
                'reseller_discount_percent' => $resellerDiscount,
                'min_dp_percent' => array_key_exists('min_dp_percent', $data)
                    ? round((float) $data['min_dp_percent'], 2)
                    : (float) $locked->min_dp_percent,
                'priority_high_fee_type' => $data['priority_high_fee_type'] ?? $locked->priority_high_fee_type,
                'priority_high_fee_value' => array_key_exists('priority_high_fee_value', $data)
                    ? round((float) $data['priority_high_fee_value'], 2)
                    : (float) $locked->priority_high_fee_value,
                'priority_urgent_fee_type' => $data['priority_urgent_fee_type'] ?? $locked->priority_urgent_fee_type,
                'priority_urgent_fee_value' => array_key_exists('priority_urgent_fee_value', $data)
                    ? round((float) $data['priority_urgent_fee_value'], 2)
                    : (float) $locked->priority_urgent_fee_value,
                'settings' => $settings,
            ]);

            $this->audit->record(
                $actor,
                'UPDATE',
                "Memperbarui pengaturan cabang: {$locked->name}",
                $locked,
                [
                    'before' => $oldData,
                    'after' => $locked->fresh()->toArray(),
                ],
                branchId: $locked->id,
            );

            return $locked;
        });
    }

    /**
     * Toggle branch active status and log activity.
     */
    public function toggleBranchStatus(Branch $branch, User $actor): Branch
    {
        return DB::transaction(function () use ($branch, $actor): Branch {
            $oldStatus = $branch->is_active;
            $newStatus = ! $oldStatus;

            if (! $newStatus) {
                $this->ensureNotLastActiveBranch($branch, 'is_active', 'Cabang aktif terakhir tidak dapat dinonaktifkan.');
            }

            $branch->update(['is_active' => $newStatus]);

            $this->audit->record(
                $actor,
                'UPDATE',
                "Mengubah status aktif cabang: {$branch->name} menjadi ".($newStatus ? 'aktif' : 'nonaktif'),
                $branch,
                [
                    'before' => ['is_active' => $oldStatus],
                    'after' => ['is_active' => $newStatus],
                ],
                branchId: $branch->id,
            );

            return $branch;
        });
    }

    /**
     * Delete a branch and log activity.
     */
    public function deleteBranch(Branch $branch, User $actor): void
    {
        DB::transaction(function () use ($branch, $actor): void {
            $locked = Branch::query()
                ->whereKey($branch->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensureNotLastActiveBranch($locked, 'branch', 'Cabang aktif terakhir tidak dapat dihapus.');

            if (User::query()
                ->where('branch_id', $locked->id)
                ->where('is_active', true)
                ->exists()) {
                throw ValidationException::withMessages([
                    'branch' => 'Cabang masih memiliki pengguna aktif dan tidak dapat dihapus.',
                ]);
            }

            $hasOpenInvoices = Invoice::query()
                ->where('branch_id', $locked->id)
                ->where(function (Builder $query): void {
                    $query->whereIn('status', [0, 1])
                        ->orWhere(function (Builder $query): void {
                            $query->where('status', 2)->where('pickup_status', 0);
                        });
                })
                ->exists();

            if ($hasOpenInvoices) {
                throw ValidationException::withMessages([
                    'branch' => 'Cabang masih memiliki pesanan aktif yang belum selesai atau belum diambil.',
                ]);
            }

            $this->audit->record(
                $actor,
                'DELETE',
                "Menghapus cabang: {$locked->name} ({$locked->code})",
                $locked,
                $locked->toArray(),
                branchId: $locked->id,
            );

            $locked->delete();
        });
    }

    private function ensureNotLastActiveBranch(Branch $branch, string $key, string $message): void
    {
        if (! $branch->is_active || $branch->trashed()) {
            return;
        }

        $active = Branch::query()
            ->where('is_active', true)
            ->lockForUpdate()
            ->get();

        if ($active->where('id', '!=', $branch->getKey())->isEmpty()) {
            throw ValidationException::withMessages([$key => $message]);
        }
    }
}
