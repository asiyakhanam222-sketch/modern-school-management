<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            foreach (['staff_id' => 'staff', 'portal_user_id' => 'portal_users'] as $field => $table) {
                $t->integer($field)->nullable()->unique();
                $t->foreign($field)->references('id')->on($table)->restrictOnDelete();
            }
        });
    }

    public function down(): void
    {
        throw new LogicException('Identity links must be preserved.');
    }
};
