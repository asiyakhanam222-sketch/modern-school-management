<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A follow-up date is optional in the legacy phone call form. Strict
        // MySQL cannot accept its former empty/zero-date sentinel.
        Schema::table('general_calls', function (Blueprint $table) {
            $table->date('follow_up_date')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('general_calls')->whereNull('follow_up_date')->exists()) {
            throw new LogicException('Cannot discard optional call follow-up dates.');
        }
        Schema::table('general_calls', function (Blueprint $table) {
            $table->date('follow_up_date')->nullable(false)->change();
        });
    }
};
