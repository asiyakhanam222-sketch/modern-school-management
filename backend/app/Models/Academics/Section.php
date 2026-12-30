<?php
namespace App\Models\Academics;
use Illuminate\Database\Eloquent\Model;
class Section extends Model {
 protected $table='sections';
 public $timestamps=false;
 protected $guarded=['*'];
}