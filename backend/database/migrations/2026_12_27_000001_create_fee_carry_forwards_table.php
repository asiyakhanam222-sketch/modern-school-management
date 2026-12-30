<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('fee_carry_forwards', function (Blueprint $table) {
            $table->id();
            // Existing legacy IDs are signed int. Keep their exact type for FKs.
            $table->integer('source_session_id');
            $table->integer('target_session_id');
            $table->integer('source_enrollment_id');
            $table->integer('target_enrollment_id');
            $table->integer('target_fee_master_id');
            // Cleared only on an explicitly recorded reversal. Nullable unique
            // columns allow historical reversals but at most one active carry.
            $table->integer('active_source_enrollment_id')->nullable()->unique('carry_active_source_unique');
            $table->integer('active_target_enrollment_id')->nullable()->unique('carry_active_target_unique');
            $table->decimal('amount', 10, 2);
            $table->date('due_date');
            $table->string('source_revision', 64);
            $table->string('preview_revision', 64);
            $table->integer('created_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->integer('cancelled_by')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();
            $table->foreign('source_session_id', 'carry_source_session_fk')->references('id')->on('academic_sessions')->restrictOnDelete();
            $table->foreign('target_session_id', 'carry_target_session_fk')->references('id')->on('academic_sessions')->restrictOnDelete();
            $table->foreign('source_enrollment_id', 'carry_source_enrollment_fk')->references('id')->on('student_session')->restrictOnDelete();
            $table->foreign('target_enrollment_id', 'carry_target_enrollment_fk')->references('id')->on('student_session')->restrictOnDelete();
            $table->foreign('target_fee_master_id', 'carry_target_master_fk')->references('id')->on('student_fees_master')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('fee_carry_forwards') && DB::table('fee_carry_forwards')->exists()) {
            throw new RuntimeException('Carry-forward provenance contains financial history and cannot be dropped.');
        }
        Schema::dropIfExists('fee_carry_forwards');
    }
};
