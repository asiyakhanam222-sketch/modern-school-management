<?php
namespace App\Models\Academics;
use Illuminate\Database\Eloquent\Model;
class GroupAssignment extends Model {
 protected $table='subject_group_class_sections';
 public $timestamps=false;
 protected $guarded=['*'];
}