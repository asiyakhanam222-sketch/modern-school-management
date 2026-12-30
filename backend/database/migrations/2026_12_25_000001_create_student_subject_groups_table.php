<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void{
 if(!app()->environment('testing') && (DB::connection()->getDatabaseName()!=='smart_school_modern'||(!DB::connection()->pretending() && DB::selectOne('SELECT DATABASE() AS db')->db!=='smart_school_modern')))throw new LogicException('Unexpected school database.');
 Schema::create('student_subject_groups',function(Blueprint $table){
 $table->increments('id');
 $table->integer('student_session_id');
 $table->integer('subject_group_id');
 $table->unique(['student_session_id','subject_group_id'],'unique_student_group');
 $table->foreign('student_session_id')->references('id')->on('student_session')->restrictOnDelete();
 $table->foreign('subject_group_id')->references('id')->on('subject_groups')->restrictOnDelete();
 });
 }
 public function down():void{throw new LogicException('Preserve student group assignment history.');}
};