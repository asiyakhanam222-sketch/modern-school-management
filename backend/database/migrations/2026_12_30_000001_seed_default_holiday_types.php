<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
 public function up():void{
  DB::transaction(function(){foreach(['Holiday','Vacation','Activity'] as $name){
   if(!DB::table('holiday_type')->whereRaw('LOWER(TRIM(type)) = LOWER(?)',[$name])->exists())DB::table('holiday_type')->insert(['type'=>$name,'is_default'=>1]);
  }});
 }
 public function down():void{ /* Preserve reference data and any calendar records already linked to it. */ }
};

