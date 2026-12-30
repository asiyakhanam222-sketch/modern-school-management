<?php
namespace App\Models\Academics;
use Illuminate\Database\Eloquent\Model;
class ClassTeacher extends Model {
 protected $table='class_teacher';
 public $timestamps=false;
 protected $guarded=['*'];
}