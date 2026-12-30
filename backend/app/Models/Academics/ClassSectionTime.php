<?php
namespace App\Models\Academics;
use Illuminate\Database\Eloquent\Model;
class ClassSectionTime extends Model {
 protected $table='class_section_times';
 public $timestamps=false;
 protected $guarded=['*'];
}