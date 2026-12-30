<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void
    {
        Schema::create('onlineexam_attempt_states',function(Blueprint $table){
            $table->id();
            $table->unsignedBigInteger('legacy_attempt_id')->unique();
            $table->unsignedBigInteger('registration_id')->index();
            $table->dateTime('started_at');
            $table->dateTime('expires_at');
            $table->dateTime('submitted_at')->nullable();
            $table->string('status',20);
            $table->longText('snapshot');
            $table->longText('answers');
            $table->decimal('score',14,2)->nullable();
            $table->decimal('total',14,2);
            $table->timestamps();
            $table->index(['registration_id','status'],'onlineexam_attempt_registration_status_idx');
        });
    }
    public function down():void
    {
        if(Schema::hasTable('onlineexam_attempt_states')&&DB::table('onlineexam_attempt_states')->exists())throw new RuntimeException('Online exam attempt history exists; refusing destructive rollback.');
        Schema::dropIfExists('onlineexam_attempt_states');
    }
};
