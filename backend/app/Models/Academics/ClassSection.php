<?php
namespace App\Models\Academics;
use Illuminate\Database\Eloquent\Model;
class ClassSection extends Model {
 protected $table='class_sections';
 public $timestamps=false;
 protected $guarded=['*'];
}