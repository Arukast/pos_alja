<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_logs', function (Blueprint $table): void {
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->index('branch_id', 'activity_logs_branch_id_index');
            $table->index('action', 'activity_logs_action_index');
            $table->index('model_type', 'activity_logs_model_type_index');
        });
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $table): void {
            $table->dropIndex('activity_logs_branch_id_index');
            $table->dropIndex('activity_logs_action_index');
            $table->dropIndex('activity_logs_model_type_index');
            $table->dropColumn([
                'ip_address',
                'user_agent',
            ]);
        });
    }
};
