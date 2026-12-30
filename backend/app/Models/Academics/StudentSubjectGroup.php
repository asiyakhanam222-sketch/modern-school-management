<?php
namespace App\Models\Academics;
use Illuminate\Database\Eloquent\Model;
class StudentSubjectGroup extends Model{
 protected $table='student_subject_groups';
 public $timestamps=false;
 protected $fillable=['student_session_id','subject_group_id'];
}