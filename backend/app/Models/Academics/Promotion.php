<?php
namespace App\Models\Academics;
use Illuminate\Database\Eloquent\Model;
class Promotion extends Model {
 protected $table='student_session';
 public $timestamps=false;
 protected $guarded=['*'];
}