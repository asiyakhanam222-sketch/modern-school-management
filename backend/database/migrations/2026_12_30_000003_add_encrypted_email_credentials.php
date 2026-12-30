<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_config', function (Blueprint $table) {
            $table->text('encrypted_credentials')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('email_config', function (Blueprint $table) {
            $table->dropColumn('encrypted_credentials');
        });
    }
};
