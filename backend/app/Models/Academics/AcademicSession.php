<?php
namespace App\Models\Academics;
use Illuminate\Database\Eloquent\Model;
class AcademicSession extends Model {
 protected $table='academic_sessions';
 public $timestamps=false;
 protected $guarded=['*'];
}