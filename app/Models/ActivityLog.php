<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ActivityLog extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'branch_id',
        'user_id',
        'username',
        'role',
        'action', // CREATE, UPDATE, DELETE, etc.
        'description',
        'model_type',
        'model_id',
        'payload',
        'ip_address',
        'user_agent',
    ];

    protected $casts = [
        'payload' => 'array',
    ];

    /**
     * Keep the audit trail append-only for Eloquent writes.
     */
    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Activity logs are append-only.');
        });

        static::deleting(static function (): void {
            throw new LogicException('Activity logs are append-only.');
        });
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
