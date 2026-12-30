<?php
namespace App\Models\Academics;
use Illuminate\Database\Eloquent\Model;
class Subject extends Model {
 protected $table='subjects';
 public $timestamps=false;
 protected $guarded=['*'];
}