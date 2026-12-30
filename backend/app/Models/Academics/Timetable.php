<?php
namespace App\Models\Academics;
use Illuminate\Database\Eloquent\Model;
class Timetable extends Model {
 protected $table='subject_timetable';
 public $timestamps=false;
 protected $guarded=['*'];
}