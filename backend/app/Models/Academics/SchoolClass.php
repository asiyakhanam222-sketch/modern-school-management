<?php
namespace App\Models\Academics;
use Illuminate\Database\Eloquent\Model;
class SchoolClass extends Model {
 protected $table='classes';
 public $timestamps=false;
 protected $guarded=['*'];
}