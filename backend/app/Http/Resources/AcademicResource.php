<?php
namespace App\Http\Resources;
use Illuminate\Http\Resources\Json\JsonResource;
class AcademicResource extends JsonResource{
 public function toArray($request):array{
 $data=(array)$this->resource;
 unset($data['created_at'],$data['updated_at']);
 foreach(['start_time','end_time','time'] as $field)if(isset($data[$field]))$data[$field]=substr($data[$field],0,5);
 return $data;
 }
}