<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('fee_reminder_dispatch_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('enabled')->default(false);
            $table->string('approved_revision',64)->nullable();
            $table->integer('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });
        Schema::create('fee_reminder_deliveries', function (Blueprint $table) {
            $table->id();
            $table->string('dedupe_key',64)->unique();
            // Historical identifiers are intentional snapshots, not cascading FKs.
            $table->integer('session_id');
            $table->integer('enrollment_id');
            $table->string('charge_key',80);
            $table->date('due_date');
            $table->date('scheduled_for');
            $table->string('channel',16);
            $table->string('recipient_role',16);
            $table->string('recipient_hash',64);
            $table->string('status',24);
            $table->string('result_code',60)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->index(['scheduled_for','channel','status'],'fee_reminder_day_status_idx');
        });
        // No default enabled row. Enabling requires authenticated confirmation.
    }

    public function down(): void
    {
        if ((Schema::hasTable('fee_reminder_deliveries') && DB::table('fee_reminder_deliveries')->exists())
            || (Schema::hasTable('fee_reminder_dispatch_settings') && DB::table('fee_reminder_dispatch_settings')->exists())) {
            throw new RuntimeException('Reminder history/configuration exists; refusing destructive rollback.');
        }
        Schema::dropIfExists('fee_reminder_deliveries');
        Schema::dropIfExists('fee_reminder_dispatch_settings');
    }
};
